<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class InstallMigrationTest extends TestCase
{
    public function testFreshInstallRunsEveryMigration(): void
    {
        $dir = dirname(__DIR__, 2) . '/src/migrations';
        $install = (string)file_get_contents($dir . '/Install.php');
        $migrations = glob($dir . '/m*.php') ?: [];

        self::assertNotEmpty($migrations);
        foreach ($migrations as $file) {
            self::assertMatchesRegularExpression(
                '/\$(\w+) = new ' . basename($file, '.php') . '\(\);.*?\$\1->safeUp\(\);/s',
                $install
            );
        }
    }
}
