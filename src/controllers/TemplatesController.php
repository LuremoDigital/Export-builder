<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\web\Controller;
use craft\web\UploadedFile;
use JsonException;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\helpers\DateFilterHelper;
use Luremo\DataExportBuilder\helpers\ExportFileHelper;
use Luremo\DataExportBuilder\helpers\ExportFormatHelper;
use Luremo\DataExportBuilder\helpers\FieldValueHelper;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\services\ScheduleService;
use Luremo\DataExportBuilder\services\TemplateService;
use Luremo\DataExportBuilder\web\assets\cp\CpAsset;
use yii\base\UserException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The control panel pages, and everything that changes an export's setup.
 */
final class TemplatesController extends Controller
{
    protected array|bool|int $allowAnonymous = false;

    /** The editor tab on which an error has to be shown. */
    private const ERROR_TABS = [
        'columns' => ['name', 'fields', 'elementType'],
        'filters' => ['filters'],
        'file' => ['format', 'queueThreshold', 'delivery', 'emailRecipients', 'webhookUrl', 'handle', 'fileName', 'sftpHost', 'sftpPort', 'sftpUsername', 'sftpPassword'],
        'schedule' => ['schedule', 'weekdays', 'notifyEmails'],
    ];

    /**
     * The list of exports, for everyone who can do something with them.
     */
    public function actionIndex(): Response
    {
        $this->requireAnyPermission();
        $exports = Plugin::$plugin->get('exports');
        $exports->failStaleRuns();

        $templates = $this->templates()->getAllTemplates();
        $schedules = Plugin::$plugin->get('schedules');

        return $this->page('index', [
            'templates' => $templates,
            'runs' => $this->templates()->getLatestRuns(),
            'elementTypes' => array_column(CapabilityHelper::allElementTypes(), 'label', 'handle'),
            'nextRuns' => array_map($schedules->getNextRunDate(...), $templates),
            'overdue' => array_map($schedules->isOverdue(...), $templates),
        ]);
    }

    /**
     * The first step of a new export: what should be in it?
     */
    public function actionNew(): Response
    {
        $this->requirePermission('manageDataExports');

        return $this->page('new', [
            'elementTypes' => array_map(
                static fn(array $type): array => $type + ['presets' => Plugin::$plugin->get('presets')->getPresetsForElementType($type['handle'])],
                CapabilityHelper::allElementTypes()
            ),
        ]);
    }

    public function actionEdit(?int $templateId = null, ?string $elementType = null, ?ExportTemplate $template = null): Response
    {
        $this->requireAnyPermission();
        $template ??= $templateId !== null ? $this->template($templateId) : $this->newTemplate((string)$elementType);
        Plugin::$plugin->get('exports')->failStaleRuns();

        $runs = $template->id !== null ? $this->templates()->getRunsForTemplate($template->id) : [];
        $variables = [
            'template' => $template,
            'typeLabel' => array_column(CapabilityHelper::allElementTypes(), 'label', 'handle')[$template->elementType] ?? $template->elementType,
            'runs' => $runs,
            'users' => User::find()
                ->id(array_filter(array_merge([$template->creatorId], array_column($runs, 'triggeredByUserId'))) ?: false)
                ->status(null)
                ->indexBy('id')
                ->all(),
            'nextRun' => Plugin::$plugin->get('schedules')->getNextRunDate($template),
            'overdue' => Plugin::$plugin->get('schedules')->isOverdue($template),
        ];

        if (!Craft::$app->getUser()->checkPermission('manageDataExports')) {
            return $template->id !== null ? $this->page('view', $variables) : throw new ForbiddenHttpException('You do not have permission to manage exports.');
        }

        $payload = $this->discoveryPayload($template);
        $delivery = Plugin::$plugin->get('deliveries')->normalizeSettings($template->settings);
        $payload['sources'] = self::keepMissingOptions($payload['sources'], $template->getSourceUid());
        foreach (['sites' => 'siteUid', 'forms' => 'formId', 'statuses' => 'statuses'] as $list => $filter) {
            $payload[$list] = self::keepMissingOptions($payload[$list], $template->filters[$filter] ?? null);
        }

        return $this->page('edit', $variables + [
            'payload' => $payload,
            'editorSettings' => [
                'payload' => $payload,
                'columns' => array_map(static fn(object $field): array => [
                    'path' => $field->fieldPath,
                    'label' => $field->columnLabel,
                    'settings' => (object)$field->settings,
                ], $template->getFieldsSorted()),
                'conditions' => $template->filters['fieldConditions'] ?? [],
                'relations' => $this->relationsWithLabels($template),
                'dateFormats' => array_map(
                    static fn(string $format): array => ['value' => $format, 'label' => (new \DateTime('2026-12-31 14:30'))->format($format)],
                    array_keys(FieldValueHelper::DATE_FORMATS)
                ),
            ],
            'dateRanges' => DateFilterHelper::rangeOptions(),
            'dateRange' => DateFilterHelper::normalizeRange($template->filters),
            'formats' => ExportFormatHelper::all(),
            'schedule' => Plugin::$plugin->get('schedules')->normalizeSettings($template->settings),
            'weekdays' => ScheduleService::WEEKDAYS,
            'delivery' => $delivery,
            'volumeOptions' => self::keepMissingOptions(Plugin::$plugin->get('deliveries')->getVolumeOptions(), $delivery['remoteVolumeUid']),
            'errorTabs' => array_keys(array_filter(
                self::ERROR_TABS,
                static fn(array $attributes): bool => array_intersect($attributes, array_keys($template->getErrors())) !== []
            )),
        ]);
    }

    /**
     * The fields and filters for another section, group or form.
     */
    public function actionFields(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission('manageDataExports');

        return $this->asJson($this->discoveryPayload($this->templates()->createTemplateFromRequest($this->request->getBodyParams())));
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('manageDataExports');

        $templateId = $this->request->getBodyParam('templateId');
        $template = $templateId ? $this->template((int)$templateId) : null;
        $payload = $this->request->getBodyParams();
        if (CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_DELIVERY) && !Craft::$app->getUser()->getIsAdmin()) {
            // Whoever changes these can have the saved password, or any environment variable, sent to a server of their own.
            $payload['settings']['delivery']['sftp'] = $template?->settings['delivery']['sftp'] ?? null;
        }
        $template = $this->templates()->createTemplateFromRequest($payload, $template);
        $template->creatorId ??= (int)Craft::$app->getUser()->getId();

        if (!$this->templates()->saveTemplate($template)) {
            $this->setFailFlash(Plugin::t('Couldn’t save export.'));
            Craft::$app->getUrlManager()->setRouteParams(['template' => $template]);

            return null;
        }

        $url = 'data-export-builder/exports/' . $template->id;
        if (!$this->request->getBodyParam('run')) {
            $this->setSuccessFlash(Plugin::t('Export saved.'));

            return $this->redirect($url);
        }

        $this->requirePermission('runDataExports');
        try {
            Plugin::$plugin->get('exports')->runTemplate($template, (int)Craft::$app->getUser()->getId());
            $this->setSuccessFlash(Plugin::t('Export saved and started.'));
        } catch (UserException $exception) {
            $this->setFailFlash($exception->getMessage());
        }

        return $this->redirect($url . '#history');
    }

    public function actionDuplicate(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('manageDataExports');
        $duplicate = $this->templates()->duplicateTemplate(
            $this->template((int)$this->request->getRequiredBodyParam('templateId')),
            (int)Craft::$app->getUser()->getId()
        );

        if ($duplicate->id === null) {
            $this->setFailFlash(implode(' ', $duplicate->getFirstErrors()));

            return $this->redirect('data-export-builder/exports');
        }

        $this->setSuccessFlash(Plugin::t('Export duplicated. Its schedule is turned off.'));

        return $this->redirect('data-export-builder/exports/' . $duplicate->id);
    }

    public function actionExportConfig(int $templateId): Response
    {
        $this->requirePermission('manageDataExports');
        $template = $this->template($templateId);

        return $this->response->sendContentAsFile(
            json_encode($this->templates()->exportTemplateConfig($template), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
            ExportFileHelper::sanitizeFileName($template->handle ?: $template->name) . '.json',
            ['mimeType' => 'application/json']
        );
    }

    public function actionImport(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('manageDataExports');

        try {
            $template = $this->importTemplate(UploadedFile::getInstanceByName('templateFile'));
        } catch (UserException $exception) {
            $this->setFailFlash($exception->getMessage());

            return $this->redirect('data-export-builder/exports');
        }

        $this->setSuccessFlash(Plugin::t('Export imported. Check it before you run it.'));

        return $this->redirect('data-export-builder/exports/' . $template->id);
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('manageDataExports');
        $this->templates()->deleteTemplate((int)$this->request->getRequiredBodyParam('templateId'));
        $this->setSuccessFlash(Plugin::t('Export deleted.'));

        return $this->redirect('data-export-builder/exports');
    }

    /**
     * @throws UserException
     */
    private function importTemplate(?UploadedFile $file): ExportTemplate
    {
        if ($file === null || $file->getHasError()) {
            throw new UserException(Plugin::t('Choose a file that was made with “Export settings”.'));
        }

        try {
            $payload = json_decode((string)file_get_contents($file->tempName), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }

        if (!is_array($payload) || !is_array($payload['template'] ?? null)) {
            throw new UserException(Plugin::t('This file does not hold an export. Choose a file that was made with “Export settings”.'));
        }

        $template = $this->templates()->createTemplateFromImport($payload, (int)Craft::$app->getUser()->getId());
        $template->handle = $this->templates()->generateUniqueHandle($template->handle ?: $template->name);

        // A section or field may not exist here yet. The editor then says so.
        if (!$this->templates()->saveTemplate($template, false)) {
            throw new UserException(Plugin::t('The export could not be imported.') . ' ' . implode(' ', $template->getFirstErrors()));
        }

        return $template;
    }

    private function newTemplate(string $elementType): ExportTemplate
    {
        if (!CapabilityHelper::supportsElementTypeHandle($elementType)) {
            throw new BadRequestHttpException('This type of data is not available.');
        }

        $presets = array_column(Plugin::$plugin->get('presets')->getPresetsForElementType($elementType), null, 'handle');
        $preset = $presets[$this->request->getQueryParam('preset')] ?? null;

        return $this->templates()->createTemplateFromRequest([
            'name' => $preset !== null ? $preset['label'] : '',
            'elementType' => $elementType,
            'filters' => $preset['filters'] ?? ($elementType === 'orders' ? ['completedOnly' => true] : []),
            'fields' => array_map(static fn(array $field): array => [
                'fieldPath' => $field['path'],
                'columnLabel' => $field['label'],
                'settings' => $field['settings'] ?? [],
            ], $preset['fields'] ?? []),
            'settings' => ['schedule' => ['notifyEmails' => [(string)Craft::$app->getUser()->getIdentity()?->email]]],
        ]);
    }

    /**
     * @return array<int, array{field:string,targets:array<int, array{id:int,label:string}>}>
     */
    private function relationsWithLabels(ExportTemplate $template): array
    {
        return array_map(static fn(array $relation): array => [
            'field' => $relation['field'],
            'targets' => array_map(static function(int $id): array {
                $element = Craft::$app->getElements()->getElementById($id, null, '*');

                return [
                    'id' => $id,
                    'label' => $element instanceof ElementInterface ? $element->getUiLabel() : Plugin::t('Deleted ({id})', ['id' => $id]),
                ];
            }, $relation['targetIds']),
        ], $template->filters['relations'] ?? []);
    }

    /**
     * Keeps a saved choice in the list when what it points to is gone. Otherwise the browser shows
     * the first option, and saving would quietly export something else.
     *
     * @param array<int, array{label:string,value:mixed}> $options
     * @return array<int, array{label:string,value:mixed}>
     */
    private static function keepMissingOptions(array $options, mixed $saved): array
    {
        foreach (array_diff(array_map(strval(...), array_filter((array)$saved)), array_map(strval(...), array_column($options, 'value'))) as $value) {
            $options[] = ['label' => Plugin::t('No longer exists ({value})', ['value' => $value]), 'value' => $value];
        }

        return $options;
    }

    /** @return array<string, mixed> */
    private function discoveryPayload(ExportTemplate $template): array
    {
        return Plugin::$plugin->get('fieldDiscovery')->getDiscoveryPayload(
            $template->elementType,
            $template->getSourceUid(),
            $template->filters['formId'] ?? null
        );
    }

    /** @param array<string, mixed> $variables */
    private function page(string $name, array $variables): Response
    {
        $this->getView()->registerAssetBundle(CpAsset::class);
        $user = Craft::$app->getUser();

        return $this->renderTemplate('data-export-builder/_cp/exports/' . $name, $variables + [
            'isPro' => CapabilityHelper::isProEdition(),
            'canManage' => $user->checkPermission('manageDataExports'),
            'canRun' => $user->checkPermission('runDataExports'),
        ]);
    }

    private function requireAnyPermission(): void
    {
        foreach (['manageDataExports', 'runDataExports', 'downloadDataExports'] as $permission) {
            if (Craft::$app->getUser()->checkPermission($permission)) {
                return;
            }
        }

        throw new ForbiddenHttpException('You do not have permission to see exports.');
    }

    private function template(int $templateId): ExportTemplate
    {
        return $this->templates()->getTemplateById($templateId)
            ?? throw new NotFoundHttpException('Export not found.');
    }

    private function templates(): TemplateService
    {
        return Plugin::$plugin->get('templates');
    }
}
