<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\models;

use craft\base\Model;
use DateTimeInterface;
use Luremo\DataExportBuilder\helpers\ExportFormatHelper;

final class ExportTemplate extends Model
{
    public ?int $id = null;
    public ?string $uid = null;
    public string $name = '';
    public string $handle = '';
    public string $elementType = 'entries';
    public string $format = 'csv';
    public array $filters = [];
    public array $settings = [];
    public ?int $creatorId = null;
    public ?DateTimeInterface $lastRunAt = null;
    /** The last moment that the schedule started this export. */
    public ?DateTimeInterface $lastScheduledSlot = null;

    /** @var ExportField[] */
    public array $fields = [];

    protected function defineRules(): array
    {
        return [
            [['name', 'handle', 'elementType', 'format'], 'required'],
            [['name', 'handle'], 'string', 'max' => 255],
            [['elementType'], 'string', 'max' => 50],
            [['format'], 'in', 'range' => ExportFormatHelper::allowedFormatHandles()],
            [['creatorId'], 'integer'],
            [['filters', 'settings', 'fields'], 'safe'],
            ['handle', 'match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_\\-]*$/'],
        ];
    }

    /**
     * The uid of the section, group, volume or product type to export, or '' for all of them.
     */
    public function getSourceUid(): string
    {
        // Templates saved before 2.0 only know sections.
        return (string)($this->filters['sourceUid'] ?? $this->filters['sectionUid'] ?? '');
    }

    /**
     * Whether every product in an order gets its own row.
     */
    public function hasLineItemRows(): bool
    {
        return $this->elementType === 'orders' && !empty($this->settings['lineItemRows']);
    }

    /**
     * Whether rows that were in an earlier successful run are left out.
     */
    public function exportsOnlyNewRows(): bool
    {
        return !empty($this->filters['onlyNewRows']);
    }

    public function hasCustomColumns(): bool
    {
        return array_filter($this->fields, static fn(ExportField $field): bool => $field->isCustom()) !== [];
    }

    /**
     * @return ExportField[]
     */
    public function getFieldsSorted(): array
    {
        $fields = $this->fields;
        usort($fields, static fn(ExportField $a, ExportField $b): int => $a->sortOrder <=> $b->sortOrder);

        return $fields;
    }
}
