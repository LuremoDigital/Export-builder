<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\models;

use craft\base\Model;

final class ExportField extends Model
{
    /** The path of a custom column. It ends in a number, because one export can have several. */
    public const CUSTOM_PREFIX = 'custom:';
    private const PLACEHOLDER = '/\{([^{}]+)\}/';

    public ?int $id = null;
    public ?string $uid = null;
    public ?int $templateId = null;
    public string $fieldPath = '';
    public string $columnLabel = '';
    public int $sortOrder = 1;
    public array $settings = [];

    protected function defineRules(): array
    {
        return [
            [['fieldPath', 'columnLabel'], 'required'],
            [['fieldPath', 'columnLabel'], 'string', 'max' => 255],
            [['sortOrder', 'templateId'], 'integer'],
            ['settings', 'safe'],
        ];
    }

    /**
     * Whether this column has a text of its own, instead of one field.
     */
    public function isCustom(): bool
    {
        return str_starts_with($this->fieldPath, self::CUSTOM_PREFIX);
    }

    /**
     * The fields that this column reads. A custom column can have any number of them.
     *
     * @return string[]
     */
    public function getSourcePaths(): array
    {
        if (!$this->isCustom()) {
            return [$this->fieldPath];
        }

        preg_match_all(self::PLACEHOLDER, (string)($this->settings['template'] ?? ''), $matches);

        return array_values(array_unique(array_map(trim(...), $matches[1])));
    }

    /**
     * The text of a custom column, with a value for each field in braces.
     *
     * @param callable(string): string $value gives the value of a field path
     */
    public function renderCustom(callable $value): string
    {
        return trim((string)preg_replace_callback(
            self::PLACEHOLDER,
            static fn(array $matches): string => $value(trim($matches[1])),
            (string)($this->settings['template'] ?? '')
        ));
    }
}
