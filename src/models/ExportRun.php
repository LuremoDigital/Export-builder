<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\models;

use craft\base\Model;
use craft\helpers\UrlHelper;
use DateTimeInterface;
use Luremo\DataExportBuilder\helpers\ExportFormatHelper;
use Luremo\DataExportBuilder\Plugin;

final class ExportRun extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public ?int $id = null;
    public ?string $uid = null;
    public int $templateId;
    public string $status = self::STATUS_QUEUED;
    public string $format = 'csv';
    public ?int $rowCount = null;
    /** The expected number of rows, known once the run has started. */
    public ?int $totalRows = null;
    public ?string $filePath = null;
    public ?string $fileName = null;
    public ?string $fileMimeType = null;
    public string $storageType = 'local';
    public ?DateTimeInterface $startedAt = null;
    public ?DateTimeInterface $finishedAt = null;
    public ?int $triggeredByUserId = null;
    public ?string $errorMessage = null;
    public array $templateSnapshot = [];
    public ?string $deliveryKey = null;
    public ?DateTimeInterface $dateCreated = null;
    public ?DateTimeInterface $dateUpdated = null;

    protected function defineRules(): array
    {
        return [
            [['templateId', 'status', 'format'], 'required'],
            [['templateId', 'rowCount', 'totalRows', 'triggeredByUserId'], 'integer'],
            [['status'], 'in', 'range' => [
                self::STATUS_QUEUED,
                self::STATUS_RUNNING,
                self::STATUS_COMPLETED,
                self::STATUS_FAILED,
            ]],
            [['format'], 'in', 'range' => ExportFormatHelper::allowedFormatHandles()],
            [['fileName'], 'string', 'max' => 255],
            [['deliveryKey'], 'string', 'max' => 64],
            [['fileMimeType'], 'string', 'max' => 100],
            [['filePath', 'errorMessage'], 'string'],
            [['templateSnapshot'], 'safe'],
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
    }

    /** A run whose delivery failed still has its file. */
    public function isDownloadable(): bool
    {
        return !$this->isActive() && $this->fileName !== null && $this->filePath !== null && is_file($this->filePath);
    }

    /** The address of the file, or null if it is gone or the current user may not have it. */
    public function getDownloadUrl(): ?string
    {
        return $this->isDownloadable() && Plugin::$plugin->get('downloads')->canDownload($this)
            ? UrlHelper::cpUrl(sprintf('data-export-builder/exports/%d/download/%d', $this->templateId, $this->id))
            : null;
    }

    public function getProgress(): int
    {
        return $this->totalRows ? (int)min(100, floor(100 * (int)$this->rowCount / $this->totalRows)) : 0;
    }
}
