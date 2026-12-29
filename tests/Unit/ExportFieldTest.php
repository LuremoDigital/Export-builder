<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\services\TemplateService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportFieldTest extends TestCase
{
    /** @return array<string, array{string, string, string[]}> */
    public static function templates(): array
    {
        return [
            'a fixed text' => ['webshop', 'webshop', []],
            'nothing' => ['', '', []],
            'fields put together' => ['{sku} / {size}: { sku }', 'A-1 / {L}: A-1', ['sku', 'size']],
            'an empty field at the end' => ['{sku} {gone}', 'A-1', ['sku', 'gone']],
            'braces that are not a field' => ['{} { {sku', '{} { {sku', []],
        ];
    }

    /** @param string[] $paths */
    #[DataProvider('templates')]
    public function testCustomColumns(string $template, string $expected, array $paths): void
    {
        $field = new ExportField(['fieldPath' => 'custom:1', 'settings' => ['template' => $template]]);
        $values = ['sku' => 'A-1', 'size' => '{L}'];

        self::assertTrue($field->isCustom());
        self::assertSame($paths, $field->getSourcePaths());
        self::assertSame($expected, $field->renderCustom(static fn(string $path): string => $values[$path] ?? ''));
    }

    public function testAnOrdinaryColumnReadsItsOwnField(): void
    {
        $field = new ExportField(['fieldPath' => 'author.email']);

        self::assertFalse($field->isCustom());
        self::assertSame(['author.email'], $field->getSourcePaths());
    }

    public function testOnlyCustomColumnsKeepATemplate(): void
    {
        $settings = ['template' => ' {title} ', 'warnWhenBlank' => '1'];
        $fields = (new TemplateService())->createTemplateFromRequest(['fields' => [
            ['fieldPath' => 'title', 'settings' => $settings],
            ['fieldPath' => 'custom:1', 'columnLabel' => 'Name', 'settings' => $settings],
            ['fieldPath' => 'custom:2', 'columnLabel' => 'Bad', 'settings' => ['template' => ['a']]],
        ]])->fields;

        self::assertSame(['warnWhenBlank' => true], $fields[0]->settings);
        self::assertSame(['warnWhenBlank' => true, 'template' => '{title}'], $fields[1]->settings);
        self::assertSame(['template' => ''], $fields[2]->settings);
    }
}
