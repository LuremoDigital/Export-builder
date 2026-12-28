<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real Craft installation. Everything a test makes is deleted afterwards.
 */
abstract class IntegrationTestCase extends TestCase
{
    /** @var int[] */
    private array $templateIds = [];

    protected function tearDown(): void
    {
        foreach ($this->templateIds as $id) {
            $this->plugin()->get('templates')->deleteTemplate($id);
        }
    }

    protected function plugin(): Plugin
    {
        $plugin = Plugin::getInstance();
        self::assertInstanceOf(Plugin::class, $plugin);

        return $plugin;
    }

    /** @param array<string, mixed> $payload */
    protected function template(array $payload): ExportTemplate
    {
        $template = $this->plugin()->get('templates')->createTemplateFromRequest($payload + ['name' => 'Integration test']);
        self::assertTrue($this->plugin()->get('templates')->saveTemplate($template), json_encode($template->getErrors()) ?: '');
        $this->templateIds[] = (int)$template->id;

        return $template;
    }

    protected function runExport(ExportTemplate $template): ExportRun
    {
        $run = $this->plugin()->get('exports')->runTemplate($template, null);
        self::assertSame(ExportRun::STATUS_COMPLETED, $run->status, $run->errorMessage ?? '');
        self::assertTrue($run->isDownloadable());
        self::assertSame($run->totalRows, $run->rowCount);

        return $run;
    }

    /** @return array<int, array<int, string|null>> */
    protected function csvRows(ExportRun $run): array
    {
        return $this->parseCsv((string)file_get_contents((string)$run->filePath));
    }

    /** @return array<int, array<int, string|null>> */
    protected function parseCsv(string $csv): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
