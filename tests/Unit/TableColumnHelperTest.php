<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\helpers\TableColumnHelper;
use PHPUnit\Framework\TestCase;

final class TableColumnHelperTest extends TestCase
{
    public function testTextOfACell(): void
    {
        self::assertSame('A & B', TableColumnHelper::text("<span class=\"x\">A\n &amp; <b>B</b></span>"));
        self::assertSame('One Two', TableColumnHelper::text('<ul><li>One</li><li>Two</li></ul>'));
        self::assertSame('Qty 3 Tax $8.19', TableColumnHelper::text('<table><tr><td>Qty</td><td>3</td></tr><tr><td>Tax</td><td>$8.19</td></tr></table>'));
        self::assertSame('Mila', TableColumnHelper::text('<div><svg><title>Mila</title><text>M</text></svg><a href="#">Mila</a></div>'));
        self::assertSame('', TableColumnHelper::text('<span class="checkbox-icon" title="Enabled"></span>'));
    }
}
