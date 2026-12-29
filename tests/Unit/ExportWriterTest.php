<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\writers\CsvExportWriter;
use Luremo\DataExportBuilder\writers\ExportWriter;
use Luremo\DataExportBuilder\writers\JsonExportWriter;
use Luremo\DataExportBuilder\writers\XlsxExportWriter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PHPUnit\Framework\TestCase;
use yii\base\Exception;

final class ExportWriterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/export-builder-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testCsvValuesSurviveARoundTrip(): void
    {
        $row = ['ends with \\', 'say \\"hi\\"', "two\nlines", 'a;b,c', '-12.50', '+31 6 12345678'];
        $this->write(new CsvExportWriter($this->path, ['a', 'b', 'c', 'd', 'e', 'f'], ';'), [$row]);

        $handle = fopen($this->path, 'rb');
        fgetcsv($handle, null, ';', '"', '');
        self::assertSame($row, fgetcsv($handle, null, ';', '"', ''));
        fclose($handle);
    }

    public function testCsvNeutralizesFormulas(): void
    {
        $this->write(new CsvExportWriter($this->path, ['Label', '=1+1']), [['@cmd', '=SUM(A1)']]);

        self::assertSame("Label,'=1+1\n'@cmd,'=SUM(A1)\n", file_get_contents($this->path));
    }

    public function testCsvCanStartWithAByteOrderMark(): void
    {
        $this->write(new CsvExportWriter($this->path, ['Naam'], ',', true), []);

        self::assertSame("\u{FEFF}Naam\n", file_get_contents($this->path));
    }

    public function testJsonIsValidWithAndWithoutRows(): void
    {
        $this->write(new JsonExportWriter($this->path, ['a']), []);
        self::assertSame([], json_decode((string)file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR));

        $this->write(new JsonExportWriter($this->path, ['a', 'b']), [['é', null], ["broken \xff", [1, 2]]]);
        self::assertSame(
            [['a' => 'é', 'b' => null], ['a' => "broken \u{FFFD}", 'b' => [1, 2]]],
            json_decode((string)file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testXlsxCellsKeepTheirType(): void
    {
        $date = new \DateTimeImmutable('2026-03-24 09:30:00');
        $this->write(new XlsxExportWriter($this->path, ['Title', 'Total', 'Date', 'Live', 'Empty'], [1 => '0.00', 2 => 'dd-mm-yyyy']), [
            ['=SUM(A1:A2)', 12.5, $date, true, ''],
            ["Crème & <b>brûlée</b>\x08", -3, null, false, null],
        ]);

        $sheet = (new XlsxReader())->load($this->path)->getActiveSheet();
        $rows = $sheet->toArray(null, false, false);

        self::assertSame(['Title', 'Total', 'Date', 'Live', 'Empty'], $rows[0]);
        self::assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        self::assertFalse($sheet->getStyle('A2')->getFont()->getBold());
        self::assertSame('=SUM(A1:A2)', $rows[1][0]);
        self::assertSame(12.5, $rows[1][1]);
        self::assertSame('0.00', $sheet->getStyle('B2')->getNumberFormat()->getFormatCode());
        self::assertSame('2026-03-24 09:30', Date::excelToDateTimeObject($rows[1][2])->format('Y-m-d H:i'));
        self::assertSame('24-03-2026', $sheet->getCell('C2')->getFormattedValue());
        self::assertTrue($rows[1][3]);
        self::assertNull($rows[1][4]);
        self::assertSame('Crème & <b>brûlée</b>', $rows[2][0]);
        self::assertSame(-3, $rows[2][1]);
        self::assertFalse($rows[2][3], 'An empty cell does not move the ones after it.');

        $sheetXml = (string)file_get_contents('zip://' . $this->path . '#xl/worksheets/sheet1.xml');
        self::assertStringNotContainsString('<f>', $sheetXml, 'Text must never become a formula.');
    }

    public function testXlsxTextIsReadBackAsItWas(): void
    {
        $columns = array_map(static fn(int $number): string => "Column $number", range(1, 28));
        $values = [' spaces ', '_x0041_', '007', 'a "quote" \'s', "two\nlines", "a\rb", "a\r\nb", ...array_fill(0, 20, ''), 'last'];
        $this->write(new XlsxExportWriter($this->path, $columns), [$values]);

        $sheet = (new XlsxReader())->load($this->path)->getActiveSheet();
        self::assertSame(array_slice($values, 0, 7), $sheet->rangeToArray('A2:G2', null, false, false)[0]);
        self::assertSame('last', (string)$sheet->getCell('AB2')->getValue());
    }

    public function testXlsxDatesKeepTheirLocalTimeAndOldOnesBecomeText(): void
    {
        $this->write(new XlsxExportWriter($this->path, ['a', 'b', 'c', 'd', 'e']), [[
            new \DateTimeImmutable('2026-07-01 23:45:10', new \DateTimeZone('Europe/Amsterdam')),
            new \DateTimeImmutable('1900-03-01'),
            new \DateTimeImmutable('1899-05-06 07:08:09'),
            new \DateTimeImmutable('1900-02-28'),
            new \DateTimeImmutable('1900-02-28 12:00:00'),
        ]]);

        $sheet = (new XlsxReader())->load($this->path)->getActiveSheet();
        self::assertSame('2026-07-01 23:45:10', $sheet->getCell('A2')->getFormattedValue());
        self::assertSame(61, $sheet->getCell('B2')->getValue());
        self::assertSame('1899-05-06 07:08:09', (string)$sheet->getCell('C2')->getValue());
        self::assertSame('1900-02-28 00:00:00', (string)$sheet->getCell('D2')->getValue());
        self::assertSame('1900-02-28 12:00:00', (string)$sheet->getCell('E2')->getValue());
    }

    public function testXlsxContinuesOnANewSheetWhenOneIsFull(): void
    {
        $writer = new XlsxExportWriter($this->path, ['Number']);
        $writer->open();
        for ($number = 1; $number <= 1048576; $number++) {
            $writer->writeRow([$number]);
        }
        $writer->close();

        self::assertStringEndsWith(
            '<c r="A1048576" s="0"><v>1048575</v></c></row></sheetData></worksheet>',
            (string)file_get_contents('zip://' . $this->path . '#xl/worksheets/sheet1.xml')
        );
        self::assertStringContainsString('<row r="1"><c r="A1" s="0"><v>1048576</v></c></row></sheetData>', (string)file_get_contents('zip://' . $this->path . '#xl/worksheets/sheet2.xml'));
        self::assertSame(['Sheet1', 'Sheet2'], (new XlsxReader())->listWorksheetNames($this->path));
    }

    public function testXlsxLeavesNoTemporaryFiles(): void
    {
        $files = static fn(): array => glob(sys_get_temp_dir() . '/xlsx*') ?: [];
        $before = $files();

        $this->write(new XlsxExportWriter($this->path, ['a']), [['1']]);
        self::assertSame($before, $files());

        $writer = new XlsxExportWriter('/no/such/folder/export.xlsx', ['a']);
        try {
            $this->write($writer, [['1']]);
            self::fail('A workbook that cannot be written has to fail.');
        } catch (Exception) {
            $writer->abort();
        }
        self::assertSame($before, $files());
    }

    public function testAFailedExportLeavesNoFile(): void
    {
        foreach ([new CsvExportWriter($this->path, ['a']), new JsonExportWriter($this->path, ['a']), new XlsxExportWriter($this->path, ['a'])] as $writer) {
            $writer->open();
            $writer->writeRow(['1']);
            $writer->abort();
            self::assertFileDoesNotExist($this->path);
        }
    }

    public function testAFullDiskIsNoticed(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('Needs /dev/full.');
        }

        $this->expectExceptionMessage('Could not write to export file');
        $this->write(new CsvExportWriter('/dev/full', ['a']), [[str_repeat('x', 100000)]]);
    }

    private function write(ExportWriter $writer, array $rows): void
    {
        $writer->open();
        foreach ($rows as $row) {
            $writer->writeRow($row);
        }
        $writer->close();
    }
}
