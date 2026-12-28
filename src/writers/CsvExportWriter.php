<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\writers;

use Luremo\DataExportBuilder\helpers\SpreadsheetCellHelper;

final class CsvExportWriter extends FileWriter
{
    public const DELIMITERS = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t"];

    /**
     * @param string[] $columnLabels
     */
    public function __construct(
        string $filePath,
        private readonly array $columnLabels,
        private readonly string $delimiter = ',',
        private readonly bool $byteOrderMark = false,
    ) {
        parent::__construct($filePath);
    }

    public function open(): void
    {
        parent::open();

        if ($this->byteOrderMark) {
            $this->write("\u{FEFF}");
        }

        $this->writeRow($this->columnLabels);
    }

    public function writeRow(array $values): void
    {
        $this->assertWritten(@fputcsv(
            $this->handle,
            array_map(SpreadsheetCellHelper::sanitize(...), $values),
            $this->delimiter,
            '"',
            // PHP's own escape character is not part of CSV and breaks values that end in a backslash.
            ''
        ));
    }
}
