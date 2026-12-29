<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\writers;

use DateTimeInterface;
use Luremo\DataExportBuilder\helpers\XmlExportHelper;
use yii\base\Exception;
use ZipArchive;

/**
 * Writes typed cells, so that totals can be summed and dates can be sorted.
 *
 * Text is always written as a text cell. A value like "=1+1" is shown as it
 * is and never runs as a formula, so it needs no apostrophe in front of it.
 *
 * Rows go to a temporary file per sheet. close() puts those in the workbook.
 */
final class XlsxExportWriter extends FileWriter
{
    /** The most characters that Excel allows in one cell. */
    private const MAX_CELL_LENGTH = 32767;
    /** The most rows that Excel allows in one sheet. */
    private const MAX_ROWS = 1048576;
    private const DATE_FORMAT = 'yyyy-mm-dd hh:mm:ss';

    private const HEADER = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const RELATIONS_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const DOCUMENT_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';

    /** @var string[] temporary file per sheet */
    private array $sheets = [];
    private int $row = 0;
    /** @var string[] column letters, for the address of a cell */
    private array $letters = [];
    /** @var array<string, int> number format => index of its style; 0 is plain and 1 is the bold header */
    private array $styles = [];

    /**
     * @param string[] $columnLabels
     * @param array<int, ?string> $numberFormats Excel format per column, for numbers and dates
     */
    public function __construct(
        private readonly string $workbookPath,
        private readonly array $columnLabels,
        private readonly array $numberFormats = [],
    ) {
        parent::__construct($workbookPath);

        // A to Z, then AA, AB and so on.
        for ($column = 1; $column <= count($columnLabels); $column++) {
            $letters = '';
            for ($rest = $column; $rest > 0; $rest = intdiv($rest - 1, 26)) {
                $letters = chr(65 + ($rest - 1) % 26) . $letters;
            }
            $this->letters[] = $letters;
        }
    }

    public function open(): void
    {
        $this->startSheet();
        $this->writeCells(array_map(fn(string $label): string => $this->textCell($label, 1), $this->columnLabels));
    }

    public function writeRow(array $values): void
    {
        if ($this->row === self::MAX_ROWS) {
            $this->finishSheet();
            $this->startSheet();
        }

        $cells = [];
        foreach ($values as $index => $value) {
            $cells[] = $this->cell($value, $this->numberFormats[$index] ?? null);
        }

        $this->writeCells($cells);
    }

    public function close(): void
    {
        $this->finishSheet();

        $zip = new ZipArchive();
        $isWritten = $zip->open($this->workbookPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
        foreach ($isWritten ? $this->parts() : [] as $name => $contents) {
            $isWritten = $isWritten && $zip->addFromString($name, $contents);
        }
        foreach ($isWritten ? $this->sheets : [] as $index => $path) {
            $isWritten = $isWritten && $zip->addFile($path, sprintf('xl/worksheets/sheet%d.xml', $index + 1));
        }

        // The archive is only written here, so this is where a full disk shows.
        if (!$isWritten || !@$zip->close()) {
            throw new Exception(sprintf('Could not write to export file "%s".', $this->workbookPath));
        }

        $this->removeSheets();
    }

    public function abort(): void
    {
        parent::abort();
        $this->removeSheets();

        if (is_file($this->workbookPath)) {
            @unlink($this->workbookPath);
        }
    }

    private function startSheet(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($path === false) {
            throw new Exception('Could not create a temporary file for the export.');
        }

        $this->sheets[] = $this->filePath = $path;
        $this->row = 0;
        parent::open();
        $this->write(self::HEADER . '<worksheet xmlns="' . self::MAIN_NS . '"><sheetData>');
    }

    private function finishSheet(): void
    {
        $this->write('</sheetData></worksheet>');
        parent::close();
    }

    private function removeSheets(): void
    {
        array_map(static fn(string $path): bool => @unlink($path), $this->sheets);
        $this->sheets = [];
    }

    /** @param string[] $cells one per column: everything after the address, or '' for an empty cell */
    private function writeCells(array $cells): void
    {
        $this->row++;
        $xml = '';
        foreach ($cells as $index => $cell) {
            $xml .= $cell !== '' ? sprintf('<c r="%s%d"%s</c>', $this->letters[$index], $this->row, $cell) : '';
        }

        $this->write('<row r="' . $this->row . '">' . $xml . '</row>');
    }

    private function cell(mixed $value, ?string $format): string
    {
        if ($value instanceof DateTimeInterface) {
            // Excel counts days since 1900, and has no time zones: it gets the time as it reads.
            $days = ($value->getTimestamp() + $value->getOffset()) / 86400 + 25569;

            // Its first two months are off by a day, and there is nothing before them. 1 March 1900 is day 61.
            return $days >= 61
                ? $this->numberCell($days, $this->style($format ?? self::DATE_FORMAT))
                : $this->textCell($value->format('Y-m-d H:i:s'));
        }

        return match (true) {
            $value === null, $value === '' => '',
            is_bool($value) => ' t="b"><v>' . (int)$value . '</v>',
            is_int($value), is_float($value) && is_finite($value) => $this->numberCell($value, $format !== null ? $this->style($format) : 0),
            default => $this->textCell((string)$value),
        };
    }

    private function numberCell(int|float $value, int $style): string
    {
        // json_encode() keeps every decimal of a float, a string cast does not.
        return sprintf(' s="%d"><v>%s</v>', $style, json_encode($value));
    }

    private function textCell(string $value, int $style = 0): string
    {
        $value = mb_substr(XmlExportHelper::cleanTextValue($value), 0, self::MAX_CELL_LENGTH);
        // Excel reads "_x0041_" as the character with that code.
        $value = preg_replace('/_(?=x[0-9a-f]{4}_)/i', '_x005F_', $value);

        // XML turns a bare carriage return into a line feed.
        return sprintf(' s="%d" t="inlineStr"><is><t xml:space="preserve">%s</t></is>', $style, str_replace("\r", '&#13;', self::escape($value)));
    }

    private function style(string $format): int
    {
        return $this->styles[$format] ??= count($this->styles) + 2;
    }

    /** @return array<string, string> the small files that make a workbook of the sheets */
    private function parts(): array
    {
        $types = $sheets = $relations = $formats = $styles = '';
        foreach (array_keys($this->sheets) as $index) {
            $number = $index + 1;
            $types .= sprintf('<Override PartName="/xl/worksheets/sheet%d.xml" ContentType="%sworksheet+xml"/>', $number, self::CONTENT_TYPE);
            $sheets .= sprintf('<sheet name="Sheet%1$d" sheetId="%1$d" r:id="rId%1$d"/>', $number);
            $relations .= sprintf('<Relationship Id="rId%1$d" Type="%2$s/worksheet" Target="worksheets/sheet%1$d.xml"/>', $number, self::DOCUMENT_NS);
        }
        foreach ($this->styles as $format => $index) {
            // Lower numbers are the formats that Excel comes with.
            $formats .= sprintf('<numFmt numFmtId="%d" formatCode="%s"/>', 164 + $index, self::escape((string)$format));
            $styles .= sprintf('<xf numFmtId="%d" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>', 164 + $index);
        }

        return [
            '[Content_Types].xml' => self::HEADER . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="' . self::CONTENT_TYPE . 'sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="' . self::CONTENT_TYPE . 'styles+xml"/>' . $types . '</Types>',
            '_rels/.rels' => self::HEADER . '<Relationships xmlns="' . self::RELATIONS_NS . '">'
                . '<Relationship Id="rId1" Type="' . self::DOCUMENT_NS . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => self::HEADER . '<workbook xmlns="' . self::MAIN_NS . '" xmlns:r="' . self::DOCUMENT_NS . '"><sheets>' . $sheets . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => self::HEADER . '<Relationships xmlns="' . self::RELATIONS_NS . '">' . $relations
                . '<Relationship Id="rIdStyles" Type="' . self::DOCUMENT_NS . '/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => self::HEADER . '<styleSheet xmlns="' . self::MAIN_NS . '">'
                . ($formats !== '' ? '<numFmts count="' . count($this->styles) . '">' . $formats . '</numFmts>' : '')
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="' . (count($this->styles) + 2) . '"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>' . $styles . '</cellXfs></styleSheet>',
        ];
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
