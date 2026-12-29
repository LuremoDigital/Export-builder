<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\services\ExportService;
use PHPUnit\Framework\TestCase;

final class ExportServiceTest extends TestCase
{
    public function testLiteDoesNotUseAThresholdThatWasSetWithPro(): void
    {
        // Without a running plugin, the edition is Lite.
        $service = new ExportService();
        $template = new ExportTemplate([
            'name' => 'Large Export',
            'handle' => 'large-export',
            'elementType' => 'entries',
            'format' => 'csv',
            'settings' => ['queueThreshold' => 100000],
        ]);

        self::assertFalse($service->shouldQueueForCount($template, 1000));
        self::assertTrue($service->shouldQueueForCount($template, 1001));
    }

    public function testXlsxMimeTypeIsSupported(): void
    {
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            \Luremo\DataExportBuilder\helpers\ExportFileHelper::fileMimeType('xlsx')
        );
    }

    public function testXmlMimeTypeIsSupported(): void
    {
        self::assertSame('application/xml', \Luremo\DataExportBuilder\helpers\ExportFileHelper::fileMimeType('xml'));
    }

    public function testXmlTemplateFileNameGetsXmlExtension(): void
    {
        // buildFileName resolves the extension through the format registry;
        // this pins the registry wiring so an XML run never downloads as
        // "*.xml-format-name" or falls back to the raw format handle.
        $template = new ExportTemplate([
            'name' => 'Orders Feed',
            'handle' => 'ordersFeed',
            'elementType' => 'entries',
            'format' => 'xml',
        ]);
        $run = new \Luremo\DataExportBuilder\models\ExportRun(['id' => 7, 'format' => 'xml', 'templateId' => 1]);

        $fileName = \Luremo\DataExportBuilder\helpers\ExportFileHelper::buildFileName($template, $run);

        self::assertMatchesRegularExpression('/^ordersfeed-\d{8}-\d{6}-7\.xml$/', $fileName);
    }

    public function testUnknownFormatMimeTypeFailsClosed(): void
    {
        // No CSV fallback: an unknown format must throw instead of quietly
        // serving text/csv for a file that is not CSV.
        $this->expectException(\InvalidArgumentException::class);
        \Luremo\DataExportBuilder\helpers\ExportFileHelper::fileMimeType('yaml');
    }

    public function testRunSnapshotPreservesTheTemplateDefinitionAtQueueTime(): void
    {
        $template = new ExportTemplate([
            'name' => 'Orders',
            'handle' => 'orders',
            'elementType' => 'orders',
            'format' => 'csv',
            'filters' => ['dateRange' => 'yesterday'],
            'settings' => ['queueThreshold' => 1000, 'delivery' => ['webhookSecret' => 'secret']],
            'fields' => [new ExportField(['fieldPath' => 'number', 'columnLabel' => 'Order Number'])],
        ]);

        $method = new \ReflectionMethod(ExportService::class, 'buildTemplateSnapshot');
        $snapshot = $method->invoke(new ExportService(), $template);
        $template->fields[0]->columnLabel = 'Changed later';

        self::assertSame('Order Number', $snapshot['fields'][0]['columnLabel']);
        self::assertSame('custom', $snapshot['filters']['dateRange']);
        self::assertSame((new \DateTimeImmutable('yesterday'))->format('Y-m-d'), $snapshot['filters']['dateFrom']);
        self::assertStringNotContainsString('secret', (string)json_encode($snapshot));
    }

    public function testRowsOfAnOrderAreMadeOneAtATime(): void
    {
        $order = new class () {
            public int $formatted = 0;

            /** @return object[] */
            public function getLineItems(): array
            {
                return array_fill(0, 500, new class ($this) {
                    public function __construct(private readonly object $order)
                    {
                    }

                    public function getSku(): string
                    {
                        return 'SKU-' . ++$this->order->formatted;
                    }
                });
            }
        };
        $template = new ExportTemplate(['elementType' => 'orders', 'settings' => ['lineItemRows' => true]]);
        $rows = (new \ReflectionMethod(ExportService::class, 'buildRows'))
            ->invoke(new ExportService(), $order, $template, [new ExportField(['fieldPath' => 'lineItems.sku'])], 'flatText');

        self::assertSame(['SKU-1'], $rows->current());
        self::assertSame(1, $order->formatted, 'The preview stops after a few rows of a large order.');
    }

    public function testRejectsInvalidCallerSuppliedDeliveryKeys(): void
    {
        $method = new \ReflectionMethod(ExportService::class, 'resolveDeliveryKey');

        foreach (['', '   ', str_repeat('x', 65)] as $deliveryKey) {
            try {
                $method->invoke(new ExportService(), $deliveryKey);
                self::fail('Expected invalid delivery key to be rejected.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPreservesAValidCallerSuppliedDeliveryKey(): void
    {
        $method = new \ReflectionMethod(ExportService::class, 'resolveDeliveryKey');

        self::assertSame('scheduled-slot-2026-07-09T12:00:00Z', $method->invoke(new ExportService(), 'scheduled-slot-2026-07-09T12:00:00Z'));
    }

    public function testGeneratesAValidDeliveryKeyWhenNoneIsSupplied(): void
    {
        $method = new \ReflectionMethod(ExportService::class, 'resolveDeliveryKey');
        $deliveryKey = $method->invoke(new ExportService(), null);

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $deliveryKey);
    }

    public function testJsonColumnsWithTheSameLabelStayApart(): void
    {
        $method = new \ReflectionMethod(ExportService::class, 'uniqueLabels');

        self::assertSame(['Title', 'Title 2', 'Title 3'], $method->invoke(null, [
            new ExportField(['columnLabel' => 'Title']),
            new ExportField(['columnLabel' => 'Title 2']),
            new ExportField(['columnLabel' => 'Title 3']),
        ]));
        self::assertSame(['Title', 'Title 2', 'Title 3'], $method->invoke(null, [
            new ExportField(['columnLabel' => 'Title']),
            new ExportField(['columnLabel' => 'Title']),
            new ExportField(['columnLabel' => 'Title']),
        ]));
    }
}
