<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\Plugin;
use PHPUnit\Framework\TestCase;

final class PluginEditionTest extends TestCase
{
    /** The Plugin Store and the licenses use these handles. Lite is first, so Craft falls back to it. */
    public function testEditionsHaveTheHandlesOfThePluginStore(): void
    {
        self::assertSame(['lite', 'pro'], Plugin::editions());
    }
}
