<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\writers;

use DateTimeInterface;
use Luremo\DataExportBuilder\helpers\XmlExportHelper;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Writes typed cells, so that totals can be summed and dates can be sorted.
 *
 * Text is always written as a text cell. A value like "=1+1" is shown as it
 * is and never runs as a formula, so it needs no apostrophe in front of it.
 */
final class XlsxExportWriter implements ExportWriter
{
    /** The most characters that Excel allows in one cell. */
    private const MAX_CELL_LENGTH = 32767;

    private readonly Writer $writer;
    private bool $isOpen = false;
    /** @var array<string, Style> */
    private array $styles = [];

    /**
     * @param string[] $columnLabels
     * @param array<int, ?string> $numberFormats Excel format per column, for numbers and dates
     */
    public function __construct(
        private readonly string $filePath,
        private readonly array $columnLabels,
        private readonly array $numberFormats = [],
    ) {
        $this->writer = new Writer();
    }

    public function open(): void
    {
        $this->writer->openToFile($this->filePath);
        $this->isOpen = true;

        $style = new Style();
        // openspout 4 styles are mutable, openspout 5 styles are not.
        $bold = method_exists($style, 'withFontBold') ? $style->withFontBold(true) : $style->setFontBold();
        $this->writer->addRow(new Row(array_map(
            static fn(string $label): Cell => new StringCell(XmlExportHelper::cleanTextValue($label), $bold),
            $this->columnLabels
        )));
    }

    public function writeRow(array $values): void
    {
        $cells = [];
        foreach ($values as $index => $value) {
            $cells[] = $this->cell($value, $this->numberFormats[$index] ?? null);
        }

        $this->writer->addRow(new Row($cells));
    }

    public function flush(): void
    {
        // openspout checks its own writes.
    }

    public function close(): void
    {
        $this->isOpen = false;
        $this->writer->close();
    }

    public function abort(): void
    {
        if ($this->isOpen) {
            $this->isOpen = false;
            try {
                // Also removes the temporary folder of the workbook.
                $this->writer->close();
            } catch (\Throwable) {
            }
        }

        if (is_file($this->filePath)) {
            @unlink($this->filePath);
        }
    }

    private function cell(mixed $value, ?string $format): Cell
    {
        return match (true) {
            $value === null, $value === '' => new EmptyCell(null, null),
            is_bool($value) => new BooleanCell($value, null),
            is_int($value), is_float($value) => new NumericCell($value, $format !== null ? $this->style($format) : null),
            $value instanceof DateTimeInterface => new DateTimeCell($value, $this->style($format ?? 'yyyy-mm-dd hh:mm:ss')),
            default => new StringCell(mb_substr(XmlExportHelper::cleanTextValue((string)$value), 0, self::MAX_CELL_LENGTH), null),
        };
    }

    private function style(string $format): Style
    {
        if (!isset($this->styles[$format])) {
            $style = new Style();
            $this->styles[$format] = method_exists($style, 'withFormat') ? $style->withFormat($format) : $style->setFormat($format);
        }

        return $this->styles[$format];
    }
}
