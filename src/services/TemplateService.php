<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use Luremo\DataExportBuilder\helpers\AdvancedFilterHelper;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\helpers\DateFilterHelper;
use Luremo\DataExportBuilder\helpers\ExportFileHelper;
use Luremo\DataExportBuilder\helpers\ExportRetentionHelper;
use Luremo\DataExportBuilder\helpers\FieldValueHelper;
use Luremo\DataExportBuilder\helpers\FilterSpecMapper;
use Luremo\DataExportBuilder\helpers\WebhookUrlHelper;
use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\records\ExportFieldRecord;
use Luremo\DataExportBuilder\records\ExportRunRecord;
use Luremo\DataExportBuilder\records\ExportTemplateRecord;
use Luremo\DataExportBuilder\writers\CsvExportWriter;
use yii\base\Exception;
use yii\base\UserException;

final class TemplateService extends Component
{
    /** Settings that the editor of Lite does not show. */
    private const PRO_SETTINGS = [
        'queueThreshold' => CapabilityHelper::FEATURE_ADVANCED_QUEUE,
        'schedule' => CapabilityHelper::FEATURE_SCHEDULES,
        'delivery' => CapabilityHelper::FEATURE_DELIVERY,
    ];

    /**
     * @return ExportTemplate[]
     */
    public function getAllTemplates(bool $includeFields = false): array
    {
        $records = ExportTemplateRecord::find()
            ->orderBy(['name' => SORT_ASC])
            ->all();

        return array_map(fn(ExportTemplateRecord $record): ExportTemplate => $this->buildTemplateModel($record, $includeFields), $records);
    }

    public function getTemplateById(int $templateId): ?ExportTemplate
    {
        $record = ExportTemplateRecord::findOne($templateId);

        return $record ? $this->buildTemplateModel($record) : null;
    }

    /**
     * @return ExportTemplate[]
     */
    public function getTemplatesForElementType(string $elementType): array
    {
        $records = ExportTemplateRecord::find()
            ->where(['elementType' => $elementType])
            ->orderBy(['name' => SORT_ASC])
            ->all();

        return array_map(fn(ExportTemplateRecord $record): ExportTemplate => $this->buildTemplateModel($record, includeFields: false), $records);
    }

    /**
     * @return ExportRun[]
     */
    public function getRunsForTemplate(int $templateId, int $limit = 20): array
    {
        $records = ExportRunRecord::find()
            ->where(['templateId' => $templateId])
            ->orderBy(['id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map([$this, 'buildRunModel'], $records);
    }

    public function getRunById(int $runId): ?ExportRun
    {
        $record = ExportRunRecord::findOne($runId);

        return $record ? $this->buildRunModel($record) : null;
    }

    /**
     * @return array<int, ExportRun> template ID => its latest run
     */
    public function getLatestRuns(): array
    {
        $runs = [];
        foreach (ExportRunRecord::find()->where(['id' => $this->latestRunIds()])->all() as $record) {
            $runs[(int)$record->templateId] = $this->buildRunModel($record);
        }

        return $runs;
    }

    /** The number of exports that need attention: a new run that succeeds clears the failure. */
    public function getFailedTemplateCount(): int
    {
        return (int)ExportRunRecord::find()
            ->where(['id' => $this->latestRunIds(), 'status' => ExportRun::STATUS_FAILED])
            ->count();
    }

    /** @return int[] */
    private function latestRunIds(): array
    {
        return array_map(intval(...), ExportRunRecord::find()->select(['MAX([[id]])'])->groupBy(['templateId'])->column());
    }

    /**
     * @param bool $validateFilters whether filters have to work on this site; an import may still need to be adjusted
     */
    public function saveTemplate(ExportTemplate $template, bool $validateFilters = true): bool
    {
        $needsHandle = $template->handle === '';
        if ($needsHandle) {
            $template->handle = $this->generateUniqueHandle($template->name);
        }

        $template->validate();

        if ($template->fields === []) {
            $template->addError('fields', Plugin::t('Choose at least one column.'));
        }

        foreach ($template->fields as $field) {
            if (!$field->validate()) {
                $template->addError('fields', sprintf('%s: %s', $field->columnLabel, implode(' ', $field->getFirstErrors())));
            }
        }

        $saved = $template->id ? $this->getTemplateById($template->id) : null;
        $this->validateEditionAccess($template, $saved);
        $this->validateSchedule($template);
        $this->validateDelivery($template);

        $existing = ExportTemplateRecord::findOne(['handle' => $template->handle]);
        if ($existing !== null && (int)$existing->id !== (int)$template->id) {
            $template->addError('handle', Plugin::t('Another export already uses this handle.'));
        }

        if (!$template->hasErrors('elementType')) {
            try {
                $checked = clone $template;
                if ($saved?->exportsOnlyNewRows() && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_NEW_ROWS)) {
                    // Lite does not run an export that was set up like this with Pro, but the rest of it can be changed.
                    $checked->filters['onlyNewRows'] = false;
                }
                $validateFilters ? Plugin::$plugin->get('queries')->build($checked) : DateFilterHelper::assertUsable($template->filters);
            } catch (UserException $exception) {
                $template->addError('filters', $exception->getMessage());
            }
        }

        if ($template->hasErrors()) {
            // The name may still change, and the handle with it.
            if ($needsHandle) {
                $template->handle = '';
            }

            return false;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $record = $template->id ? ExportTemplateRecord::findOne($template->id) : new ExportTemplateRecord();
            if ($record === null) {
                throw new Exception('Unable to load export template record.');
            }

            // A new or changed schedule starts at its next moment, not with the one that just passed.
            $schedules = Plugin::$plugin->get('schedules');
            $schedule = $schedules->normalizeSettings($template->settings);
            if ($schedule['enabled'] && $schedule !== $schedules->normalizeSettings(is_array($record->settingsJson) ? $record->settingsJson : [])) {
                $template->lastScheduledSlot = new \DateTime();
                $record->lastScheduledSlot = Db::prepareDateForDb($template->lastScheduledSlot);
            }

            $record->name = $template->name;
            $record->handle = $template->handle;
            $record->elementType = $template->elementType;
            $record->format = $template->format;
            $record->filtersJson = $template->filters;
            $record->settingsJson = $template->settings;
            $record->creatorId = $template->creatorId;
            $record->save(false);

            $template->id = (int)$record->id;
            $template->uid = $record->uid;

            ExportFieldRecord::deleteAll(['templateId' => $template->id]);
            foreach ($template->getFieldsSorted() as $sortOrder => $field) {
                $fieldRecord = new ExportFieldRecord();
                $fieldRecord->templateId = $template->id;
                $fieldRecord->fieldPath = $field->fieldPath;
                $fieldRecord->columnLabel = $field->columnLabel;
                $fieldRecord->sortOrder = $sortOrder + 1;
                $fieldRecord->settingsJson = $field->settings;
                $fieldRecord->save(false);

                $field->id = (int)$fieldRecord->id;
                $field->templateId = $template->id;
                $field->sortOrder = $sortOrder + 1;
                $field->uid = $fieldRecord->uid;
            }

            $transaction->commit();
        } catch (\Throwable $exception) {
            $transaction->rollBack();

            throw $exception;
        }

        return true;
    }

    private function validateEditionAccess(ExportTemplate $template, ?ExportTemplate $saved): void
    {
        if (!CapabilityHelper::supportsElementTypeHandle($template->elementType)) {
            $template->addError('elementType', Plugin::t('This type of data needs the Pro edition, or a plugin that is not installed.'));
        }

        if (!CapabilityHelper::supportsFormat($template->format)) {
            $template->addError('format', Plugin::t('This file format needs the Pro edition.'));
        }

        if (array_filter($template->fields, static fn(ExportField $field): bool => $field->isCustom()) !== [] && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_CUSTOM_COLUMNS)) {
            $template->addError('fields', Plugin::t('Custom columns need the Pro edition.'));
        }

        $settings = $template->settings;
        // What was set up with Pro may stay in the export. Lite does not use it.
        $isChanged = static fn(string $key): bool => ($settings[$key] ?? null) != ($saved?->settings[$key] ?? null);
        if (
            $isChanged('queueThreshold')
            && (int)($settings['queueThreshold'] ?? ExportService::DEFAULT_QUEUE_THRESHOLD) !== ExportService::DEFAULT_QUEUE_THRESHOLD
            && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_ADVANCED_QUEUE)
        ) {
            $template->addError('queueThreshold', Plugin::t('Changing when an export goes to the queue needs the Pro edition.'));
        }

        if ($isChanged('schedule') && !empty($settings['schedule']['enabled']) && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_SCHEDULES)) {
            $template->addError('schedule', Plugin::t('Schedules need the Pro edition.'));
        }

        $delivery = is_array($settings['delivery'] ?? null) ? $settings['delivery'] : [];
        if (
            $isChanged('delivery')
            && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_DELIVERY)
            && array_filter(array_intersect_key($delivery, ['emailRecipients' => 1, 'webhookUrl' => 1, 'remoteVolumeUid' => 1]) + ['sftp' => $delivery['sftp']['host'] ?? '']) !== []
        ) {
            $template->addError('delivery', Plugin::t('Delivery by email, webhook, volume or SFTP needs the Pro edition.'));
        }
    }

    private function validateSchedule(ExportTemplate $template): void
    {
        $schedule = is_array($template->settings['schedule'] ?? null) ? $template->settings['schedule'] : [];
        if (empty($schedule['enabled']) || !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_SCHEDULES)) {
            return;
        }

        if (($schedule['frequency'] ?? null) === 'weekly' && empty($schedule['weekdays'])) {
            $template->addError('weekdays', Plugin::t('Choose at least one day.'));
        }

        $this->validateEmails($template, 'notifyEmails', $schedule['notifyEmails'] ?? []);
    }

    private function validateDelivery(ExportTemplate $template): void
    {
        if (!CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_DELIVERY)) {
            return;
        }

        $delivery = is_array($template->settings['delivery'] ?? null) ? $template->settings['delivery'] : [];
        $this->validateEmails($template, 'emailRecipients', $delivery['emailRecipients'] ?? []);

        $webhookUrl = (string)($delivery['webhookUrl'] ?? '');
        if ($webhookUrl !== '') {
            try {
                WebhookUrlHelper::assertValidConfiguration((string)App::parseEnv($webhookUrl));
            } catch (\InvalidArgumentException $exception) {
                $template->addError('webhookUrl', $exception->getMessage());
            }
        }

        $fileName = ExportFileHelper::customFileName($template, new ExportRun(['id' => PHP_INT_MAX]));
        if ($fileName !== null && !ExportFileHelper::isUsableFileName($fileName)) {
            $template->addError('fileName', Plugin::t('This cannot be used as a file name. Leave out / \\ : * ? " < > |, check the words in braces, and keep it short.'));
        }

        $this->validateSftp($template, DeliveryService::normalizeSftp($delivery['sftp'] ?? null));
    }

    /**
     * @param array{host:string,port:int,username:string,password:string,privateKey:string} $sftp
     */
    private function validateSftp(ExportTemplate $template, array $sftp): void
    {
        if ($sftp['host'] === '') {
            return;
        }

        if (str_contains($sftp['host'], '://')) {
            $template->addError('sftpHost', Plugin::t('Fill in only the name of the server, without sftp://.'));
        }
        if ($sftp['port'] < 1 || $sftp['port'] > 65535) {
            $template->addError('sftpPort', Plugin::t('A port is a number from 1 to 65535.'));
        }
        if ($sftp['username'] === '') {
            $template->addError('sftpUsername', Plugin::t('Fill in the username for the SFTP server.'));
        }
        if ($sftp['password'] === '' && $sftp['privateKey'] === '') {
            $template->addError('sftpPassword', Plugin::t('Fill in a password or a private key.'));
        }
    }

    /**
     * @param string[] $emails addresses or environment variables
     */
    private function validateEmails(ExportTemplate $template, string $attribute, array $emails): void
    {
        foreach ($emails as $email) {
            $parsed = DeliveryService::parseEmails([$email]);
            $invalid = array_filter($parsed, static fn(string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) === false);
            if ($parsed === [] || $invalid !== []) {
                $template->addError($attribute, Plugin::t('“{email}” is not a valid email address.', ['email' => $email]));
            }
        }
    }

    /**
     * Deletes an export with its history and its files.
     */
    public function deleteTemplate(int $templateId): bool
    {
        $paths = ExportRunRecord::find()
            ->select(['filePath'])
            ->where(['templateId' => $templateId])
            ->andWhere(['not', ['filePath' => null]])
            ->column();

        if (!ExportTemplateRecord::deleteAll(['id' => $templateId])) {
            return false;
        }

        array_map(ExportFileHelper::deleteFile(...), $paths);

        return true;
    }

    /**
     * Copies an export. The copy has its schedule turned off, so that nothing is sent twice.
     */
    public function duplicateTemplate(ExportTemplate $template, int $creatorId): ExportTemplate
    {
        $settings = $template->settings;
        if (is_array($settings['schedule'] ?? null)) {
            $settings['schedule']['enabled'] = false;
        }

        $duplicate = new ExportTemplate([
            'name' => Plugin::t('{name} (copy)', ['name' => $template->name]),
            'handle' => $this->generateUniqueHandle($template->handle . '-copy'),
            'elementType' => $template->elementType,
            'format' => $template->format,
            'filters' => $template->filters,
            'settings' => $settings,
            'creatorId' => $creatorId,
            'fields' => array_map(static fn(ExportField $field): ExportField => new ExportField([
                'fieldPath' => $field->fieldPath,
                'columnLabel' => $field->columnLabel,
                'sortOrder' => $field->sortOrder,
                'settings' => $field->settings,
            ]), $template->getFieldsSorted()),
        ]);

        // An outdated filter has to be fixed in the copy, it does not stop the copying.
        $this->saveTemplate($duplicate, false);

        return $duplicate;
    }

    public function generateUniqueHandle(string $value): string
    {
        $base = $this->generateHandle($value);
        $handle = $base;
        $index = 2;

        while (ExportTemplateRecord::find()->where(['handle' => $handle])->exists()) {
            $handle = sprintf('%s-%d', $base, $index++);
        }

        return $handle;
    }

    /**
     * @return array<string, mixed>
     */
    public function exportTemplateConfig(ExportTemplate $template): array
    {
        $settings = $template->settings;
        // Addresses and secrets stay on this site.
        unset($settings['delivery'], $settings['schedule']['notifyEmails'], $settings['schedule']['lastScheduledAt']);

        return [
            'template' => [
                'name' => $template->name,
                'handle' => $template->handle,
                'elementType' => $template->elementType,
                'format' => $template->format,
                'filters' => $template->filters,
                'settings' => $settings,
                'fields' => array_map(static fn(ExportField $field): array => [
                    'fieldPath' => $field->fieldPath,
                    'columnLabel' => $field->columnLabel,
                    'sortOrder' => $field->sortOrder,
                    'settings' => $field->settings,
                ], $template->getFieldsSorted()),
            ],
        ];
    }

    /**
     * Builds a template from an exported one. Its schedule is turned off and it is not delivered
     * anywhere, until someone on this site turns that on.
     *
     * @param array<string, mixed> $payload
     */
    public function createTemplateFromImport(array $payload, ?int $creatorId = null): ExportTemplate
    {
        $config = is_array($payload['template'] ?? null) ? $payload['template'] : [];
        $settings = is_array($config['settings'] ?? null) ? $config['settings'] : [];
        unset($settings['delivery']);
        if (is_array($settings['schedule'] ?? null)) {
            $settings['schedule']['enabled'] = false;
        }

        $template = $this->createTemplateFromRequest(array_merge($config, ['settings' => $settings]));
        $template->creatorId = $creatorId;

        return $template;
    }

    /**
     * Fills a template with posted values. Whether they make sense together is checked when it is saved.
     *
     * @param array<string, mixed> $payload
     */
    public function createTemplateFromRequest(array $payload, ?ExportTemplate $template = null): ExportTemplate
    {
        $savedSettings = $template?->settings ?? [];
        $hadOnlyNewRows = (bool)$template?->exportsOnlyNewRows();
        $template ??= new ExportTemplate();
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $csv = is_array($settings['csv'] ?? null) ? $settings['csv'] : [];
        $delivery = is_array($settings['delivery'] ?? null) ? $settings['delivery'] : [];
        $schedule = is_array($settings['schedule'] ?? null) ? $settings['schedule'] : [];
        $schedule['notifyEmails'] = $this->normalizeStringList($schedule['notifyEmails'] ?? []);
        if (($schedule['frequency'] ?? '') !== 'hourly' && preg_match('/^(\d{1,2}):(\d{2})/', self::scalarString($schedule['time'] ?? ''), $time)) {
            [, $schedule['hour'], $schedule['minute']] = $time;
        }

        $handle = self::scalarString($payload['handle'] ?? '');
        $template->name = self::scalarString($payload['name'] ?? '');
        $template->handle = $handle !== '' ? $this->generateHandle($handle) : '';
        $template->elementType = self::scalarString($payload['elementType'] ?? 'entries');
        $template->format = self::scalarString($payload['format'] ?? 'csv');
        $template->filters = $this->normalizeFilters(is_array($payload['filters'] ?? null) ? $payload['filters'] : [], $template->elementType);
        $template->settings = [
            'queueThreshold' => max(0, (int)self::scalarString($settings['queueThreshold'] ?? ExportService::DEFAULT_QUEUE_THRESHOLD)),
            'retentionDays' => ExportRetentionHelper::normalizeDays($settings['retentionDays'] ?? null),
            'lineItemRows' => $template->elementType === 'orders' && filter_var(self::scalarString($settings['lineItemRows'] ?? ''), FILTER_VALIDATE_BOOLEAN),
            'csv' => [
                'delimiter' => isset(CsvExportWriter::DELIMITERS[$csv['delimiter'] ?? '']) ? $csv['delimiter'] : 'comma',
                'bom' => filter_var(self::scalarString($csv['bom'] ?? ''), FILTER_VALIDATE_BOOLEAN),
            ],
            'schedule' => array_merge((new ScheduleService())->normalizeSettings(['schedule' => $schedule]), [
                'weekdays' => array_values(array_intersect(ScheduleService::WEEKDAYS, is_array($schedule['weekdays'] ?? null) ? $schedule['weekdays'] : [])),
            ]),
            'delivery' => [
                'emailRecipients' => $this->normalizeStringList($delivery['emailRecipients'] ?? []),
                'emailSubject' => self::scalarString($delivery['emailSubject'] ?? ''),
                'webhookUrl' => self::scalarString($delivery['webhookUrl'] ?? ''),
                'webhookSecret' => self::scalarString($delivery['webhookSecret'] ?? ''),
                'remoteVolumeUid' => self::scalarString($delivery['remoteVolumeUid'] ?? ''),
                'remoteSubpath' => self::scalarString($delivery['remoteSubpath'] ?? ''),
                'keepLocalCopy' => !array_key_exists('keepLocalCopy', $delivery) || (bool)$delivery['keepLocalCopy'],
                'fileName' => self::scalarString($delivery['fileName'] ?? ''),
                'sftp' => DeliveryService::normalizeSftp($delivery['sftp'] ?? null),
            ],
        ];

        // Without this, saving in Lite would quietly clear what was set up with Pro.
        if (!empty($settings['removeDelivery'])) {
            unset($savedSettings['delivery']);
        }
        foreach (self::PRO_SETTINGS as $key => $feature) {
            if (isset($savedSettings[$key]) && !CapabilityHelper::hasFeature($feature)) {
                $template->settings[$key] = $savedSettings[$key];
            }
        }
        if ($hadOnlyNewRows && !isset($payload['filters']['onlyNewRows']) && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_NEW_ROWS)) {
            $template->filters['onlyNewRows'] = true;
        }

        $template->fields = $this->hydrateFieldsFromRequest(is_array($payload['fields'] ?? null) ? $payload['fields'] : []);

        return $template;
    }

    /**
     * Brings the filters in one shape, without dropping any that turn out to be invalid.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $filters, string $elementType): array
    {
        $rows = static fn(string $key): array => array_values(array_filter(
            is_array($filters[$key] ?? null) ? $filters[$key] : [],
            static fn(mixed $row): bool => is_array($row) && self::scalarString($row['field'] ?? '') !== ''
        ));

        // A date that does not exist stays as it is, so that it is reported.
        $date = static fn(string $key): ?string => DateFilterHelper::normalizeDateInput($filters[$key] ?? null)
            ?? (empty($filters[$key]) ? null : (self::scalarString($filters[$key]) ?: null));

        return [
            'sourceUid' => self::scalarString($filters['sourceUid'] ?? $filters['sectionUid'] ?? '') ?: null,
            'siteUid' => self::scalarString($filters['siteUid'] ?? '') ?: null,
            'formId' => $this->normalizeIntegerInput($filters['formId'] ?? null),
            'dateField' => self::scalarString($filters['dateField'] ?? '') ?: null,
            'dateRange' => DateFilterHelper::normalizeRange($filters),
            'dateFrom' => $date('dateFrom'),
            'dateTo' => $date('dateTo'),
            'completedOnly' => $elementType === 'orders' && filter_var(self::scalarString($filters['completedOnly'] ?? ''), FILTER_VALIDATE_BOOLEAN),
            'onlyNewRows' => filter_var(self::scalarString($filters['onlyNewRows'] ?? ''), FILTER_VALIDATE_BOOLEAN),
            'statuses' => $this->normalizeStringList(is_array($filters['statuses'] ?? null) ? $filters['statuses'] : []),
            'keyword' => self::scalarString($filters['keyword'] ?? ''),
            'fieldConditions' => array_map(static function(array $row): array {
                $operator = self::scalarString($row['operator'] ?? '');

                return [
                    'field' => self::scalarString($row['field']),
                    'operator' => $operator,
                    'value' => AdvancedFilterHelper::needsValue($operator) ? self::scalarString($row['value'] ?? '') : '',
                ];
            }, $rows('fieldConditions')),
            'relations' => array_map(static fn(array $row): array => [
                'field' => self::scalarString($row['field']),
                'targetIds' => FilterSpecMapper::normalizeTargetIds($row['targetIds'] ?? []),
            ], $rows('relations')),
        ];
    }

    private static function scalarString(mixed $value): string
    {
        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     * @return ExportField[]
     */
    private function hydrateFieldsFromRequest(array $fields): array
    {
        $models = [];

        foreach (array_values($fields) as $index => $field) {
            $fieldPath = is_array($field) ? self::scalarString($field['fieldPath'] ?? '') : '';
            if ($fieldPath === '') {
                continue;
            }

            $pathSegments = explode('.', $fieldPath);
            $columnLabel = self::scalarString($field['columnLabel'] ?? '');

            $model = new ExportField([
                'fieldPath' => $fieldPath,
                'columnLabel' => $columnLabel !== '' ? $columnLabel : (string)(end($pathSegments) ?: $fieldPath),
                'sortOrder' => (int)($field['sortOrder'] ?? ($index + 1)),
                'settings' => $this->normalizeFieldSettings($field['settings'] ?? null),
            ]);
            if ($model->isCustom()) {
                $model->settings['template'] = self::scalarString($field['settings']['template'] ?? '');
                $model->columnLabel = $columnLabel !== '' ? $columnLabel : Plugin::t('Custom column');
            }

            $models[] = $model;
        }

        usort($models, static fn(ExportField $a, ExportField $b): int => $a->sortOrder <=> $b->sortOrder);

        return $models;
    }

    /**
     * @return array{separator?:string,decimalPlaces?:int,warnWhenBlank?:bool,dateFormat?:string}
     */
    private function normalizeFieldSettings(mixed $settings): array
    {
        if (!is_array($settings)) {
            return [];
        }

        $normalized = [];
        $separator = $settings['separator'] ?? null;
        if (is_scalar($separator)) {
            $separator = (string)$separator;
            if (trim($separator) !== '' && mb_strlen($separator) <= 20) {
                $normalized['separator'] = $separator;
            }
        }

        if (filter_var($settings['warnWhenBlank'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $normalized['warnWhenBlank'] = true;
        }

        if (is_numeric($settings['decimalPlaces'] ?? null)) {
            $decimalPlaces = (int)$settings['decimalPlaces'];
            if ($decimalPlaces >= 0 && $decimalPlaces <= 6) {
                $normalized['decimalPlaces'] = $decimalPlaces;
            }
        }

        $dateFormat = $settings['dateFormat'] ?? null;
        if (is_string($dateFormat) && isset(FieldValueHelper::DATE_FORMATS[$dateFormat]) && $dateFormat !== FieldValueHelper::DATE_FORMAT) {
            $normalized['dateFormat'] = $dateFormat;
        }

        return $normalized;
    }

    private function buildTemplateModel(ExportTemplateRecord $record, bool $includeFields = true): ExportTemplate
    {
        $template = new ExportTemplate([
            'id' => (int)$record->id,
            'uid' => $record->uid,
            'name' => $record->name,
            'handle' => $record->handle,
            'elementType' => $record->elementType,
            'format' => $record->format,
            'filters' => is_array($record->filtersJson) ? $record->filtersJson : [],
            'settings' => is_array($record->settingsJson) ? $record->settingsJson : [],
            'creatorId' => $record->creatorId !== null ? (int)$record->creatorId : null,
            'lastRunAt' => self::toDateTime($record->lastRunAt),
            'lastScheduledSlot' => self::toDateTime($record->lastScheduledSlot),
        ]);

        if ($includeFields) {
            $template->fields = array_map(
                static fn(ExportFieldRecord $fieldRecord): ExportField => new ExportField([
                    'id' => (int)$fieldRecord->id,
                    'uid' => $fieldRecord->uid,
                    'templateId' => (int)$fieldRecord->templateId,
                    'fieldPath' => $fieldRecord->fieldPath,
                    'columnLabel' => $fieldRecord->columnLabel,
                    'sortOrder' => (int)$fieldRecord->sortOrder,
                    'settings' => is_array($fieldRecord->settingsJson) ? $fieldRecord->settingsJson : [],
                ]),
                ExportFieldRecord::find()
                    ->where(['templateId' => $record->id])
                    ->orderBy(['sortOrder' => SORT_ASC])
                    ->all()
            );
        }

        return $template;
    }

    private function buildRunModel(ExportRunRecord $record): ExportRun
    {
        return new ExportRun([
            'id' => (int)$record->id,
            'uid' => $record->uid,
            'templateId' => (int)$record->templateId,
            'status' => $record->status,
            'format' => $record->format,
            'rowCount' => $record->rowCount !== null ? (int)$record->rowCount : null,
            'totalRows' => $record->totalRows !== null ? (int)$record->totalRows : null,
            'filePath' => $record->filePath,
            'fileName' => $record->fileName,
            'fileMimeType' => $record->fileMimeType,
            'storageType' => $record->storageType,
            'startedAt' => self::toDateTime($record->startedAt),
            'finishedAt' => self::toDateTime($record->finishedAt),
            'triggeredByUserId' => $record->triggeredByUserId !== null ? (int)$record->triggeredByUserId : null,
            'errorMessage' => $record->errorMessage,
            'templateSnapshot' => is_array($record->templateSnapshotJson) ? $record->templateSnapshotJson : [],
            'deliveryKey' => $record->deliveryKey,
            'dateCreated' => self::toDateTime($record->dateCreated),
            'dateUpdated' => self::toDateTime($record->dateUpdated),
        ]);
    }

    private function generateHandle(string $value): string
    {
        $handle = trim((string)preg_replace('/[^a-zA-Z0-9_\\-]+/', '-', strtolower(StringHelper::toAscii(trim($value), 'en'))), '-');

        return match (true) {
            $handle === '' => 'export',
            // A handle has to start with a letter.
            !ctype_alpha($handle[0]) => 'export-' . ltrim($handle, '_-'),
            default => $handle,
        };
    }

    /** The database holds UTC, the control panel shows the time zone of the site. */
    private static function toDateTime(mixed $value): ?\DateTime
    {
        return DateTimeHelper::toDateTime($value) ?: null;
    }

    private function normalizeIntegerInput(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int)$value : null;
    }

    /**
     * @return string[]
     */
    private function normalizeStringList(mixed $value): array
    {
        $values = is_array($value) ? $value : (preg_split('/[\r\n,;]+/', (string)$value) ?: []);

        return array_values(array_unique(array_filter(
            array_map(self::scalarString(...), $values),
            static fn(string $item): bool => $item !== ''
        )));
    }
}
