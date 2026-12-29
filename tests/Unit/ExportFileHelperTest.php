<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\helpers\ExportFileHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportFileHelperTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function fileNames(): array
    {
        return [
            'plain' => ['ORDERS_20261229 (1).csv', true],
            'accents' => ['bestellingen-één.csv', true],
            'another folder' => ['../orders.csv', false],
            'a Windows folder' => ['in\\orders.csv', false],
            'hidden' => ['.orders.csv', false],
            'an unknown placeholder' => ['orders-{week}.csv', false],
            'a line break' => ["orders\n.csv", false],
            'broken text' => ["orders\xff.csv", false],
            'too long' => [str_repeat('a', 201), false],
        ];
    }

    #[DataProvider('fileNames')]
    public function testOnlySafeFileNamesAreUsable(string $name, bool $usable): void
    {
        self::assertSame($usable, ExportFileHelper::isUsableFileName($name));
    }
}
