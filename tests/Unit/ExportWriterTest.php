<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\writers\CsvExportWriter;
use Luremo\DataExportBuilder\writers\ExportWriter;
use Luremo\DataExportBuilder\writers\JsonExportWriter;
use Luremo\DataExportBuilder\writers\XlsxExportWriter;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase;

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

        $reader = new Reader();
        $reader->open($this->path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        self::assertSame(['Title', 'Total', 'Date', 'Live', 'Empty'], $rows[0]);
        self::assertSame('=SUM(A1:A2)', $rows[1][0]);
        self::assertSame(12.5, $rows[1][1]);
        self::assertSame('2026-03-24 09:30', $rows[1][2]->format('Y-m-d H:i'));
        self::assertTrue($rows[1][3]);
        self::assertSame('Crème & <b>brûlée</b>', $rows[2][0]);
        self::assertSame(-3, $rows[2][1]);

        $sheetXml = (string)file_get_contents('zip://' . $this->path . '#xl/worksheets/sheet1.xml');
        self::assertStringNotContainsString('<f>', $sheetXml, 'Text must never become a formula.');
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
