<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\QueryAbortedException;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use Luremo\DataExportBuilder\events\ExportRowEvent;
use Luremo\DataExportBuilder\events\ExportRunEvent;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\helpers\DateFilterHelper;
use Luremo\DataExportBuilder\helpers\ExportFileHelper;
use Luremo\DataExportBuilder\helpers\ExportFormatHelper;
use Luremo\DataExportBuilder\helpers\ExportRetentionHelper;
use Luremo\DataExportBuilder\helpers\FieldValueHelper;
use Luremo\DataExportBuilder\helpers\SpreadsheetCellHelper;
use Luremo\DataExportBuilder\helpers\TableColumnHelper;
use Luremo\DataExportBuilder\jobs\RunExportJob;
use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\records\ExportRunRecord;
use Luremo\DataExportBuilder\records\ExportTemplateRecord;
use Luremo\DataExportBuilder\writers\CsvExportWriter;
use Luremo\DataExportBuilder\writers\ExportWriter;
use Luremo\DataExportBuilder\writers\JsonExportWriter;
use Luremo\DataExportBuilder\writers\XlsxExportWriter;
use Luremo\DataExportBuilder\writers\XmlExportWriter;
use yii\base\Exception;
use yii\base\UserException;

final class ExportService extends Component
{
    /** Lets other code change the values of a row, in the preview and in the file. */
    public const EVENT_DEFINE_ROW = 'defineRow';

    /** Tells other code that a run has finished or failed. A failed run has a different status. */
    public const EVENT_AFTER_RUN = 'afterRun';

    public const DEFAULT_QUEUE_THRESHOLD = 1000;
    private const BATCH_SIZE = 200;

    /** A running export saves its progress after every batch, so this long a silence means that it was killed. */
    private const STALE_AFTER = '-1 hour';

    /** How many seconds a run waits for another run of the same export. */
    private const LOCK_TIMEOUT = 30;

    /**
     * Starts an export. A small one finishes right away, a large one goes to the queue.
     *
     * @throws UserException if the export cannot run as it is set up
     */
    public function runTemplate(ExportTemplate $template, ?int $userId, bool $forceQueue = false, ?string $deliveryKey = null): ExportRun
    {
        if (!$forceQueue) {
            $this->assertEditionRuntimeAccess($template);
            $forceQueue = $this->shouldQueueForCount($template, $this->countRows(Plugin::$plugin->get('queries')->build($template), $template));
        }

        $run = $this->createRunRecord($template, $userId, $deliveryKey);
        if (!$forceQueue) {
            return $this->performRun((int)$run->id);
        }

        try {
            Craft::$app->getQueue()->push(new RunExportJob(['runId' => $run->id]));
        } catch (\Throwable $exception) {
            // Without a job the run would wait forever.
            ExportRunRecord::deleteAll(['id' => $run->id]);

            throw $exception;
        }

        return $run;
    }

    /**
     * Runs a queued export. Never throws for a failed export: the run records the reason.
     *
     * @param null|callable(int, int): void $progressCallback
     */
    public function performRun(int $runId, ?callable $progressCallback = null): ExportRun
    {
        // Two workers can pick up the same run. Only the first one gets it.
        $claimed = $this->updateRun($runId, [
            'status' => ExportRun::STATUS_RUNNING,
            'startedAt' => Db::prepareDateForDb(new \DateTime()),
        ], ExportRun::STATUS_QUEUED);

        if ($claimed) {
            $run = $this->getRun($runId);
            try {
                $this->execute($run, $progressCallback);
            } finally {
                $mutex = Craft::$app->getMutex();
                if ($mutex->isAcquired(self::lockName($run->templateId))) {
                    $mutex->release(self::lockName($run->templateId));
                }
            }
        } else {
            $this->failStaleRuns();
        }

        return $this->getRun($runId);
    }

    public function shouldQueueForCount(ExportTemplate $template, int $count): bool
    {
        // A threshold that was set with Pro stays saved, but does not count in Lite.
        $threshold = CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_ADVANCED_QUEUE) ? $template->settings['queueThreshold'] ?? null : null;

        return $count > (int)($threshold ?? self::DEFAULT_QUEUE_THRESHOLD);
    }

    /**
     * Runs the export again for the same period and columns, also if the template has changed.
     *
     * With only new rows, the file can hold more than the first time. A receiver may not skip it as a file it already has.
     */
    public function retryRun(ExportRun $run, int $userId): ExportRun
    {
        $template = $this->templateForRun($run);

        return $this->runTemplate($template, $userId, true, $template->exportsOnlyNewRows() ? null : $run->deliveryKey);
    }

    /**
     * The first rows of an export that may not have been saved yet.
     *
     * @return array{total:int,columns:string[],rows:array<int, array<int, string>>}
     * @throws UserException if the export cannot run as it is set up
     */
    public function preview(ExportTemplate $template, int $limit = 5): array
    {
        $this->assertEditionRuntimeAccess($template);

        $queries = Plugin::$plugin->get('queries');
        $query = $queries->build($template);
        $total = $this->countRows($query, $template);
        $queries->eagerLoad($query, $template);
        $fields = $template->getFieldsSorted();
        $rows = [];
        foreach ($query->limit(min($limit, self::queryLimit($query) ?? $limit))->all() as $element) {
            foreach ($this->buildRows($element, $template, $fields, FieldValueHelper::MODE_FLAT_TEXT) as $row) {
                $rows[] = $row;
                if (count($rows) === $limit) {
                    break 2;
                }
            }
        }

        return [
            'total' => $total,
            'columns' => array_map(static fn(ExportField $field): string => $field->columnLabel, $fields),
            'rows' => array_map(
                static fn(array $row): array => array_map(
                    static fn(mixed $value): string => StringHelper::truncate((string)$value, 120, '…'),
                    $row
                ),
                $rows
            ),
        ];
    }

    /**
     * The rows for Craft's own export button on an element index.
     *
     * Craft goes through the rows more than once, so this cannot be a generator.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportElementQuery(ElementQueryInterface $query, ExportTemplate $template): array
    {
        $this->assertEditionRuntimeAccess($template);
        Plugin::$plugin->get('queries')->eagerLoad($query, $template);

        $fields = $template->getFieldsSorted();
        $labels = self::uniqueLabels($fields);
        $rows = [];

        foreach (self::batches($query) as $elements) {
            foreach ($elements as $element) {
                foreach ($this->buildRows($element, $template, $fields, FieldValueHelper::MODE_FLAT_TEXT) as $values) {
                    $rows[] = array_combine($labels, array_map(SpreadsheetCellHelper::sanitize(...), $values));
                }
            }
        }

        return $rows;
    }

    /**
     * The rows for Craft's own export button, with the columns of the element list itself.
     *
     * @param ExportField[] $columns from TableColumnHelper
     * @return array<int, array<string, mixed>>
     */
    public function exportTableColumns(ElementQueryInterface $query, array $columns): array
    {
        TableColumnHelper::prepareQuery($query, $columns);
        $labels = self::uniqueLabels($columns);
        $rows = [];

        foreach (self::batches($query) as $elements) {
            foreach ($elements as $element) {
                $rows[] = array_combine($labels, array_map(
                    static fn(ExportField $column): mixed => SpreadsheetCellHelper::sanitize(TableColumnHelper::value($element, $column->fieldPath)),
                    $columns
                ));
            }
        }

        return $rows;
    }

    /**
     * Marks runs as failed whose process was killed, for example by a server restart or a memory limit.
     */
    public function failStaleRuns(): int
    {
        $reason = Plugin::t('The export stopped before it was finished. The server may have restarted or run out of memory.');
        $stale = ExportRunRecord::find()
            ->where(['status' => ExportRun::STATUS_RUNNING])
            ->andWhere(['<', 'dateUpdated', Db::prepareDateForDb(new \DateTime(self::STALE_AFTER))])
            ->all();

        $failed = 0;
        foreach ($stale as $run) {
            if (!$this->updateRun((int)$run->id, [
                'status' => ExportRun::STATUS_FAILED,
                'errorMessage' => $reason,
                'finishedAt' => Db::prepareDateForDb(new \DateTime()),
            ], ExportRun::STATUS_RUNNING)) {
                continue;
            }

            $failed++;
            $this->forgetRows((int)$run->id);
            $template = $run->triggeredByUserId === null ? Plugin::$plugin->get('templates')->getTemplateById((int)$run->templateId) : null;
            if ($template !== null) {
                Plugin::$plugin->get('deliveries')->notifyFailure($template, $reason);
            }
            $this->afterRun((int)$run->id);
        }

        return $failed;
    }

    /**
     * Deletes files that are older than their template keeps them. The run stays in the history.
     */
    public function cleanupExpiredFiles(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $retentionDays = [];
        foreach (ExportTemplateRecord::find()->select(['id', 'settingsJson'])->all() as $template) {
            $settings = is_array($template->settingsJson) ? $template->settingsJson : [];
            $retentionDays[(int)$template->id] = ExportRetentionHelper::normalizeDays($settings['retentionDays'] ?? null);
        }

        $cleaned = 0;
        $runs = ExportRunRecord::find()
            ->where(['templateId' => array_keys(array_filter($retentionDays))])
            ->andWhere(['not', ['filePath' => null]])
            ->andWhere(['not', ['finishedAt' => null]]);

        foreach ($runs->each(100) as $run) {
            if (
                ExportRetentionHelper::isExpired($run->finishedAt, (int)$retentionDays[(int)$run->templateId], $now)
                && ExportFileHelper::deleteFile((string)$run->filePath)
            ) {
                $run->filePath = null;
                $run->save(false);
                $cleaned++;
            }
        }

        return $cleaned;
    }

    /**
     * @param null|callable(int, int): void $progressCallback
     */
    private function execute(ExportRun $run, ?callable $progressCallback): void
    {
        $runId = (int)$run->id;
        $template = null;
        $result = ['status' => ExportRun::STATUS_COMPLETED];

        try {
            $template = $this->templateForRun($run);
            $this->assertEditionRuntimeAccess($template);

            // Two runs at the same time would both find the same new rows.
            if ($template->exportsOnlyNewRows() && !Craft::$app->getMutex()->acquire(self::lockName($run->templateId), self::LOCK_TIMEOUT)) {
                throw new UserException(Plugin::t('Another run of this export is still busy. The new rows come with the next run.'));
            }

            $filePath = ExportFileHelper::buildFilePath($template, $run);
            $written = $this->writeFile($template, $runId, $filePath, $progressCallback);

            // Deleting an export also deletes its files, but this one was not known yet.
            if (Plugin::$plugin->get('templates')->getRunById($runId) === null) {
                ExportFileHelper::deleteFile($filePath);

                return;
            }

            $run->rowCount = $written['rows'];
            $run->filePath = $filePath;
            $run->fileName = ExportFileHelper::customFileName($template, $run) ?? basename($filePath);
            $run->fileMimeType = ExportFileHelper::fileMimeType($template->format);
            $this->updateRun($runId, [
                'rowCount' => $run->rowCount,
                'filePath' => $run->filePath,
                'fileName' => $run->fileName,
                'fileMimeType' => $run->fileMimeType,
            ]);
            $result['errorMessage'] = $written['warning'];

            $delivery = Plugin::$plugin->get('deliveries')->deliverRun($template, $run);
            $result['storageType'] = $delivery['storageType'];
            if ($delivery['errors'] !== []) {
                // The file itself is fine, so it stays available for download.
                $result['status'] = ExportRun::STATUS_FAILED;
                $result['errorMessage'] = Plugin::t('The file is ready, but it was not delivered everywhere.') . ' ' . implode(' ', $delivery['errors']);
            } elseif (!$delivery['keepLocalCopy'] && ExportFileHelper::deleteFile($filePath)) {
                $result['filePath'] = null;
            }
        } catch (\Throwable $exception) {
            $result['status'] = ExportRun::STATUS_FAILED;
            $result['errorMessage'] = $this->describeFailure($exception);
        }

        $finishedAt = Db::prepareDateForDb(new \DateTime());
        if ($result['status'] === ExportRun::STATUS_FAILED) {
            $this->forgetRows($runId);
        }
        // From here on, the rows of a completed run are not new anymore.
        $this->updateRun($runId, $result + ['finishedAt' => $finishedAt]);

        if ($result['status'] === ExportRun::STATUS_COMPLETED) {
            ExportTemplateRecord::updateAll(['lastRunAt' => $finishedAt], ['id' => $run->templateId]);
        } elseif ($template !== null && $run->triggeredByUserId === null) {
            Plugin::$plugin->get('deliveries')->notifyFailure($template, $result['errorMessage']);
        }
        $this->afterRun($runId);
    }

    private function afterRun(int $runId): void
    {
        if (!$this->hasEventHandlers(self::EVENT_AFTER_RUN)) {
            return;
        }

        try {
            $this->trigger(self::EVENT_AFTER_RUN, new ExportRunEvent(['run' => $this->getRun($runId)]));
        } catch (\Throwable $exception) {
            // The run itself is done, and its result is saved.
            Craft::error($exception, 'data-export-builder');
        }
    }

    /**
     * @param null|callable(int, int): void $progressCallback
     * @return array{rows:int,warning:?string}
     */
    private function writeFile(ExportTemplate $template, int $runId, string $filePath, ?callable $progressCallback): array
    {
        $queries = Plugin::$plugin->get('queries');
        $query = $queries->build($template);
        $total = $this->countRows($query, $template);
        $this->updateRun($runId, ['totalRows' => $total, 'rowCount' => 0]);
        $queries->eagerLoad($query, $template);

        $fields = $template->getFieldsSorted();
        $mode = match ($template->format) {
            ExportFormatHelper::FORMAT_JSON => 'json',
            ExportFormatHelper::FORMAT_XLSX => FieldValueHelper::MODE_XLSX,
            default => FieldValueHelper::MODE_FLAT_TEXT,
        };
        $requiredFields = array_filter($fields, static fn(ExportField $field): bool => !empty($field->settings['warnWhenBlank']));
        $blanks = [];
        $missing = null;
        $rows = 0;

        $writer = $this->createWriter($template, $filePath);
        try {
            $writer->open();

            foreach (self::batches($query) as $elements) {
                foreach ($elements as $element) {
                    $missing ??= FieldValueHelper::missingColumns($element, $fields, array_column(
                        Plugin::$plugin->get('fieldDiscovery')->discoverFields($template->elementType, $template->getSourceUid(), $template->filters['formId'] ?? null),
                        'path'
                    ));
                    foreach ($this->buildRows($element, $template, $fields, $mode) as $values) {
                        $writer->writeRow($values);
                        $rows++;

                        foreach ($requiredFields as $index => $field) {
                            if ($values[$index] === '' || $values[$index] === null) {
                                $blanks[$field->columnLabel] = ($blanks[$field->columnLabel] ?? 0) + 1;
                            }
                        }
                    }
                }

                if ($template->exportsOnlyNewRows()) {
                    $this->rememberRows($runId, $elements);
                }

                $writer->flush();
                $this->updateRun($runId, ['rowCount' => $rows]);
                if ($progressCallback !== null) {
                    $progressCallback($rows, $total);
                }
            }

            $writer->close();
        } catch (\Throwable $exception) {
            $writer->abort();

            throw $exception;
        }

        return ['rows' => $rows, 'warning' => $this->describeBlanks($blanks, $missing ?? [])];
    }

    private static function lockName(int $templateId): string
    {
        return 'data-export-builder-' . $templateId;
    }

    /** They count as exported once the run is completed. */
    private function rememberRows(int $runId, array $elements): void
    {
        Db::batchInsert(ExportRunRecord::ROWS_TABLE, ['elementId', 'siteId', 'runId'], array_map(
            static fn(object $element): array => [(int)$element->id, (int)($element->siteId ?? 0), $runId],
            $elements
        ));
    }

    /** The rows of a failed run are still new. */
    private function forgetRows(int $runId): void
    {
        Db::delete(ExportRunRecord::ROWS_TABLE, ['runId' => $runId]);
    }

    private function createWriter(ExportTemplate $template, string $filePath): ExportWriter
    {
        $fields = $template->getFieldsSorted();
        $labels = array_map(static fn(ExportField $field): string => $field->columnLabel, $fields);
        $csv = is_array($template->settings['csv'] ?? null) ? $template->settings['csv'] : [];

        return match ($template->format) {
            ExportFormatHelper::FORMAT_CSV => new CsvExportWriter(
                $filePath,
                $labels,
                CsvExportWriter::DELIMITERS[$csv['delimiter'] ?? 'comma'] ?? ',',
                !empty($csv['bom'])
            ),
            ExportFormatHelper::FORMAT_JSON => new JsonExportWriter($filePath, self::uniqueLabels($fields)),
            ExportFormatHelper::FORMAT_XLSX => new XlsxExportWriter($filePath, $labels, array_map(self::numberFormat(...), $fields)),
            ExportFormatHelper::FORMAT_XML => new XmlExportWriter(
                $filePath,
                StringHelper::toCamelCase($template->elementType),
                self::uniqueNames(array_map(
                    static fn(ExportField $field): string => $field->isCustom() ? StringHelper::toCamelCase($field->columnLabel) : $field->fieldPath,
                    $fields
                ))
            ),
            default => throw new Exception(sprintf('Unsupported export format "%s".', $template->format)),
        };
    }

    /** The Excel format of a column, if its settings ask for one. */
    private static function numberFormat(ExportField $field): ?string
    {
        $decimalPlaces = $field->settings['decimalPlaces'] ?? null;
        if (is_int($decimalPlaces)) {
            return $decimalPlaces > 0 ? '0.' . str_repeat('0', $decimalPlaces) : '0';
        }

        return FieldValueHelper::DATE_FORMATS[$field->settings['dateFormat'] ?? ''] ?? null;
    }

    /**
     * One row, or a row for every product in an order. An order without products keeps one row.
     *
     * @param ExportField[] $fields
     * @return \Generator<int, array<int, mixed>>
     */
    private function buildRows(mixed $element, ExportTemplate $template, array $fields, string $mode): \Generator
    {
        if (!$template->hasLineItemRows()) {
            yield $this->defineRow(self::buildRow($element, $fields, $mode), $element, $template, $fields, $mode);

            return;
        }

        foreach ($element->getLineItems() ?: [null] as $lineItem) {
            $row = self::buildRow($element, $fields, $mode, ['lineItems' => $lineItem]);
            yield $this->defineRow($row, $element, $template, $fields, $mode, $lineItem);
        }
    }

    /**
     * @param array<int, mixed> $row
     * @param ExportField[] $fields
     * @return array<int, mixed>
     */
    private function defineRow(array $row, mixed $element, ExportTemplate $template, array $fields, string $mode, mixed $lineItem = null): array
    {
        if (!$this->hasEventHandlers(self::EVENT_DEFINE_ROW)) {
            return $row;
        }

        $labels = self::uniqueLabels($fields);
        $event = new ExportRowEvent([
            'template' => $template,
            'element' => $element,
            'lineItem' => $lineItem,
            'values' => array_combine($labels, $row),
        ]);
        $this->trigger(self::EVENT_DEFINE_ROW, $event);

        // A new value can be anything, such as a date or an element. The others are ready.
        return array_map(static function(string $label, mixed $old, ExportField $field) use ($event, $mode): mixed {
            $new = $event->values[$label] ?? null;

            return match (true) {
                $new === $old => $old,
                // This is text in every format.
                $field->isCustom() => (string)FieldValueHelper::normalizeResolvedValue($new, FieldValueHelper::MODE_FLAT_TEXT),
                default => FieldValueHelper::normalizeResolvedValue($new, $mode),
            };
        }, $labels, $row, $fields);
    }

    /**
     * @param ExportField[] $fields
     * @param array{lineItems?:mixed} $lineItem the one line item that this row is about, instead of all of them
     * @return array<int, mixed>
     */
    private static function buildRow(mixed $element, array $fields, string $mode, array $lineItem = []): array
    {
        return array_map(static function(ExportField $field) use ($element, $mode, $lineItem): mixed {
            $decimalPlaces = $field->settings['decimalPlaces'] ?? null;
            $value = static fn(string $path, string $mode): mixed => FieldValueHelper::resolveFieldValue(
                $lineItem !== [] && str_starts_with($path, 'lineItems.') ? $lineItem : $element,
                $path,
                $mode,
                (string)($field->settings['separator'] ?? FieldValueHelper::DEFAULT_SEPARATOR),
                is_int($decimalPlaces) ? $decimalPlaces : null,
                (string)($field->settings['dateFormat'] ?? FieldValueHelper::DATE_FORMAT)
            );

            return $field->isCustom()
                ? $field->renderCustom(static fn(string $path): string => (string)$value($path, FieldValueHelper::MODE_FLAT_TEXT))
                : $value($field->fieldPath, $mode);
        }, $fields);
    }

    /**
     * JSON keys have to be unique, or the last column with a label would replace the others.
     *
     * @param ExportField[] $fields
     * @return string[]
     */
    private static function uniqueLabels(array $fields): array
    {
        return self::uniqueNames(array_map(static fn(ExportField $field): string => $field->columnLabel, $fields));
    }

    /**
     * @param string[] $names
     * @return string[]
     */
    private static function uniqueNames(array $names): array
    {
        $unique = [];
        foreach ($names as $name) {
            $candidate = $name;
            for ($number = 2; in_array($candidate, $unique, true); $number++) {
                $candidate = sprintf('%s %d', $name, $number);
            }

            $unique[] = $candidate;
        }

        return $unique;
    }

    /**
     * @param array<string, int> $blanks column label => number of blank cells
     * @param ExportField[] $missing columns with a field that is gone
     */
    private function describeBlanks(array $blanks, array $missing): ?string
    {
        $parts = array_map(
            static fn(string $label, int $count): string => Plugin::t('“{column}” is empty in {count, plural, =1{1 row} other{# rows}}.', [
                'column' => $label,
                'count' => $count,
            ]),
            array_map(strval(...), array_keys($blanks)),
            $blanks
        );
        foreach ($missing as $field) {
            $parts[] = Plugin::t($field->isCustom()
                ? '“{column}” is not complete, because a field in it does not exist.'
                : '“{column}” is empty, because its field no longer exists.', ['column' => $field->columnLabel]);
        }

        return $parts !== [] ? implode(' ', $parts) : null;
    }

    private function describeFailure(\Throwable $exception): string
    {
        // Only a UserException is written for the user. Others may hold paths or SQL.
        if ($exception instanceof UserException) {
            return $exception->getMessage();
        }

        Craft::error($exception, 'data-export-builder');

        return Plugin::t('Something went wrong while making the file. The details are in Craft’s log.');
    }

    private function assertEditionRuntimeAccess(ExportTemplate $template): void
    {
        if (!CapabilityHelper::supportsElementTypeHandle($template->elementType)) {
            throw new UserException(Plugin::t('This type of data needs the Pro edition, or a plugin that is not installed.'));
        }

        if (!CapabilityHelper::supportsFormat($template->format)) {
            throw new UserException(Plugin::t('This file format needs the Pro edition.'));
        }

        if ($template->hasCustomColumns() && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_CUSTOM_COLUMNS)) {
            throw new UserException(Plugin::t('Custom columns need the Pro edition.'));
        }
    }

    /**
     * Reads the rows in groups, so that a large export does not fill the memory.
     *
     * @return \Generator<int, array<int, mixed>>
     */
    private static function batches(mixed $query): \Generator
    {
        try {
            yield from Db::batch($query, self::BATCH_SIZE);
        } catch (QueryAbortedException) {
            // Craft stops a query that cannot match anything, for example on a site without sections.
        }
    }

    private function countRows(mixed $query, ExportTemplate $template): int
    {
        // Other code can set a limit or an offset. A count in SQL leaves those out.
        $limit = self::queryLimit($query);
        $offset = max(0, (int)$query->offset);
        $count = max(0, (int)(clone $query)->limit(null)->offset(null)->count() - $offset);
        $count = min($count, $limit ?? $count);
        if ($count === 0 || !$template->hasLineItemRows()) {
            return $count;
        }

        $orders = (clone $query)->select(['id' => 'elements.id']);
        if ($limit === null && $offset === 0) {
            // Which orders are in it only depends on their order when there is a limit.
            $orders->orderBy([]);
        }

        // The left join keeps an order without products, which is one row too.
        return (int)(new Query())
            ->from(['orders' => $orders])
            ->leftJoin(['lineItems' => '{{%commerce_lineitems}}'], '[[lineItems.orderId]] = [[orders.id]]')
            ->count();
    }

    /** The limit that other code gave the query, if there is one. */
    private static function queryLimit(mixed $query): ?int
    {
        // Yii sees anything else, such as -1, as no limit.
        return ctype_digit((string)$query->limit) ? (int)$query->limit : null;
    }

    private function getRun(int $runId): ExportRun
    {
        return Plugin::$plugin->get('templates')->getRunById($runId)
            ?? throw new Exception(sprintf('Export run %d could not be found.', $runId));
    }

    private function updateRun(int $runId, array $values, ?string $onlyWithStatus = null): bool
    {
        return ExportRunRecord::updateAll(
            $values + ['dateUpdated' => Db::prepareDateForDb(new \DateTime())],
            array_filter(['id' => $runId, 'status' => $onlyWithStatus])
        ) > 0;
    }

    private function createRunRecord(ExportTemplate $template, ?int $userId, ?string $deliveryKey): ExportRun
    {
        $record = new ExportRunRecord();
        $record->templateId = $template->id;
        $record->status = ExportRun::STATUS_QUEUED;
        $record->format = $template->format;
        $record->triggeredByUserId = $userId;
        $record->templateSnapshotJson = $this->buildTemplateSnapshot($template) + [
            'destinations' => Plugin::$plugin->get('deliveries')->destinationMark($template->settings),
        ];
        $record->deliveryKey = $this->resolveDeliveryKey($deliveryKey);
        $record->save(false);

        return $this->getRun((int)$record->id);
    }

    private function resolveDeliveryKey(?string $deliveryKey): string
    {
        if ($deliveryKey === null) {
            return bin2hex(random_bytes(16));
        }

        if (trim($deliveryKey) === '' || StringHelper::length($deliveryKey) > 64) {
            throw new \InvalidArgumentException('Delivery keys must contain at most 64 non-whitespace characters.');
        }

        return $deliveryKey;
    }

    /**
     * The template as it was when the run started, with the delivery settings of today:
     * a retry after fixing the webhook has to use the new address.
     */
    private function templateForRun(ExportRun $run): ExportTemplate
    {
        $current = Plugin::$plugin->get('templates')->getTemplateById($run->templateId)
            ?? throw new UserException(Plugin::t('This export no longer exists.'));
        $snapshot = $run->templateSnapshot;
        if ($snapshot === []) {
            return $current;
        }

        $settings = is_array($snapshot['settings'] ?? null) ? $snapshot['settings'] : [];

        return new ExportTemplate([
            'id' => $run->templateId,
            'name' => (string)($snapshot['name'] ?? $current->name),
            'handle' => (string)($snapshot['handle'] ?? $current->handle),
            'elementType' => (string)($snapshot['elementType'] ?? $current->elementType),
            'format' => (string)($snapshot['format'] ?? $run->format),
            'filters' => is_array($snapshot['filters'] ?? null) ? $snapshot['filters'] : [],
            'settings' => array_merge($settings, array_intersect_key($current->settings, ['delivery' => true, 'schedule' => true])),
            'fields' => array_map(static fn(array $field): ExportField => new ExportField([
                'fieldPath' => (string)($field['fieldPath'] ?? ''),
                'columnLabel' => (string)($field['columnLabel'] ?? ''),
                'sortOrder' => (int)($field['sortOrder'] ?? 1),
                'settings' => is_array($field['settings'] ?? null) ? $field['settings'] : [],
            ]), is_array($snapshot['fields'] ?? null) ? $snapshot['fields'] : []),
        ]);
    }

    /** @return array<string, mixed> */
    private function buildTemplateSnapshot(ExportTemplate $template): array
    {
        return [
            'name' => $template->name,
            'handle' => $template->handle,
            'elementType' => $template->elementType,
            'format' => $template->format,
            'filters' => DateFilterHelper::freeze($template->filters),
            'settings' => array_diff_key($template->settings, ['delivery' => true, 'schedule' => true]),
            'fields' => array_map(static fn(ExportField $field): array => [
                'fieldPath' => $field->fieldPath,
                'columnLabel' => $field->columnLabel,
                'sortOrder' => $field->sortOrder,
                'settings' => $field->settings,
            ], $template->getFieldsSorted()),
        ];
    }
}
