<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\services\TemplateService;
use PHPUnit\Framework\TestCase;

final class TemplateServiceTest extends TestCase
{
    public function testCreateTemplateFromRequestNormalizesHandlesDatesAndFields(): void
    {
        $service = new TemplateService();

        $template = $service->createTemplateFromRequest([
            'name' => ' Orders Export ',
            'handle' => 'Orders Export!!!',
            'elementType' => 'entries',
            'format' => 'json',
            'filters' => [
                'formId' => '42',
                'dateFrom' => [
                    'year' => '2026',
                    'month' => '03',
                    'day' => '20',
                ],
                'dateTo' => '2026-03-24 17:30:00',
            ],
            'settings' => [
                'queueThreshold' => '250',
                'retentionDays' => '30',
            ],
            'fields' => [
                [
                    'fieldPath' => 'title',
                    'columnLabel' => '',
                    'sortOrder' => 2,
                ],
                [
                    'fieldPath' => 'author.email',
                    'columnLabel' => 'Author Email',
                    'sortOrder' => 1,
                ],
            ],
        ]);

        self::assertSame('Orders Export', $template->name);
        self::assertSame('orders-export', $template->handle);
        self::assertSame('json', $template->format);
        self::assertSame(42, $template->filters['formId']);
        self::assertSame('2026-03-20', $template->filters['dateFrom']);
        self::assertSame('2026-03-24', $template->filters['dateTo']);
        self::assertSame(250, $template->settings['queueThreshold']);
        self::assertSame(30, $template->settings['retentionDays']);
        self::assertSame('Author Email', $template->fields[0]->columnLabel);
        self::assertSame('title', $template->fields[1]->fieldPath);
        self::assertSame('title', $template->fields[1]->columnLabel);
    }

    public function testCreateTemplateFromRequestDefaultsInvalidOptionalValues(): void
    {
        $service = new TemplateService();

        $template = $service->createTemplateFromRequest([
            'name' => 'Basic Export',
            'handle' => '',
            'filters' => [
                'formId' => 'not-a-number',
                'dateFrom' => 'not-a-date',
            ],
            'settings' => [
                'retentionDays' => 'soon',
            ],
            'fields' => [
                [
                    'fieldPath' => '',
                    'columnLabel' => 'Ignore me',
                ],
                [
                    'fieldPath' => 'slug',
                ],
            ],
        ]);

        self::assertSame('', $template->handle, 'A blank handle is generated when saving.');
        self::assertNull($template->filters['formId']);
        // Saving reports it. Dropping it here would widen the period.
        self::assertSame('not-a-date', $template->filters['dateFrom']);
        self::assertNull($template->settings['retentionDays']);
        self::assertCount(1, $template->fields);
        self::assertSame('slug', $template->fields[0]->columnLabel);
    }

    public function testCreateTemplateFromRequestNormalizesSupportedFieldSettings(): void
    {
        $template = (new TemplateService())->createTemplateFromRequest([
            'name' => 'Accounting',
            'fields' => [
                [
                    'fieldPath' => 'lineItems.sku',
                    'settings' => [
                        'separator' => ' | ',
                        'decimalPlaces' => '2',
                        'warnWhenBlank' => '1',
                        'unknown' => 'discard me',
                    ],
                ],
                [
                    'fieldPath' => 'lineItems.title',
                    'settings' => [
                        'separator' => ['invalid'],
                        'warnWhenBlank' => '0',
                    ],
                ],
            ],
        ]);

        self::assertSame([
            'separator' => ' | ',
            'warnWhenBlank' => true,
            'decimalPlaces' => 2,
        ], $template->fields[0]->settings);
        self::assertSame([], $template->fields[1]->settings);
    }

    public function testTemplateConfigExportAndImportRoundTripPortableSettings(): void
    {
        $service = new TemplateService();
        $config = $service->exportTemplateConfig(new ExportTemplate([
            'id' => 12,
            'uid' => 'saved-template-uid',
            'name' => 'Orders Accounting',
            'handle' => 'orders-accounting',
            'elementType' => 'orders',
            'format' => 'csv',
            'filters' => ['completedOnly' => true],
            'settings' => [
                'queueThreshold' => 1000,
                'lineItemRows' => true,
                'delivery' => [
                    'webhookUrl' => 'https://example.test/hook',
                    'webhookSecret' => 'secret',
                    'sftp' => ['host' => 'sftp.example.test', 'password' => 'secret'],
                    'remoteVolumeUid' => 'volume-uid',
                ],
                'schedule' => [
                    'enabled' => true,
                    'frequency' => 'daily',
                    'lastScheduledAt' => '2026-07-01 10:00:00',
                ],
            ],
            'fields' => [
                new ExportField([
                    'id' => 9,
                    'fieldPath' => 'lineItems.sku',
                    'columnLabel' => 'Line Item SKUs',
                    'sortOrder' => 2,
                    'settings' => ['separator' => ' | '],
                ]),
                new ExportField([
                    'id' => 8,
                    'fieldPath' => 'number',
                    'columnLabel' => 'Order Number',
                    'sortOrder' => 1,
                ]),
            ],
        ]));

        self::assertArrayNotHasKey('id', $config['template']);
        self::assertSame('number', $config['template']['fields'][0]['fieldPath']);
        self::assertArrayNotHasKey('delivery', $config['template']['settings']);
        self::assertArrayNotHasKey('lastScheduledAt', $config['template']['settings']['schedule']);

        $imported = $service->createTemplateFromImport($config, 5);

        self::assertNull($imported->id);
        self::assertSame(5, $imported->creatorId);
        self::assertSame('orders-accounting', $imported->handle);
        self::assertTrue($imported->filters['completedOnly']);
        self::assertSame('Order Number', $imported->fields[0]->columnLabel);
        self::assertSame(['separator' => ' | '], $imported->fields[1]->settings);
        self::assertTrue($imported->hasLineItemRows());
        self::assertFalse($imported->settings['schedule']['enabled'], 'An import never starts by itself.');
        self::assertSame('', $imported->settings['delivery']['webhookUrl']);
        self::assertSame('', $imported->settings['delivery']['sftp']['host']);
    }

    public function testImportIgnoresDeliverySettings(): void
    {
        $template = (new TemplateService())->createTemplateFromImport(['template' => [
            'name' => 'Untrusted',
            'settings' => ['schedule' => 'daily', 'delivery' => ['webhookUrl' => 'https://example.test/hook', 'emailRecipients' => ['a@example.test']]],
            'fields' => ['not an array', ['fieldPath' => ['nested']], ['fieldPath' => 'title']],
        ]]);

        self::assertSame('', $template->settings['delivery']['webhookUrl']);
        self::assertSame([], $template->settings['delivery']['emailRecipients']);
        self::assertCount(1, $template->fields);
    }

    public function testHandlesAlwaysStartWithALetter(): void
    {
        $service = new TemplateService();

        self::assertSame('export-2026-orders', $service->createTemplateFromRequest(['handle' => '2026 Orders'])->handle);
        self::assertSame('export', $service->createTemplateFromRequest(['handle' => '!!!'])->handle);
    }

    public function testInvalidFiltersAreKeptSoThatSavingCanReportThem(): void
    {
        $filters = (new TemplateService())->createTemplateFromRequest([
            'elementType' => 'orders',
            'filters' => [
                'sectionUid' => 'legacy-uid',
                'dateFrom' => '2026-01-01',
                'statuses' => ['live', 'deleted', ''],
                'keyword' => ' annual report ',
                'completedOnly' => '1',
                'fieldConditions' => [
                    ['field' => 'title', 'operator' => 'contains', 'value' => ' Smith, John '],
                    ['field' => 'body', 'operator' => 'empty', 'value' => 'left over'],
                    ['field' => '', 'operator' => 'eq', 'value' => 'blank row'],
                ],
                'relations' => [
                    ['field' => 'topics', 'targetIds' => '12, 12, no, 15'],
                    ['field' => 'missing', 'targetIds' => ''],
                ],
            ],
        ])->filters;

        self::assertSame('legacy-uid', $filters['sourceUid']);
        self::assertSame('custom', $filters['dateRange']);
        self::assertSame(['live', 'deleted'], $filters['statuses']);
        self::assertSame('annual report', $filters['keyword']);
        self::assertTrue($filters['completedOnly']);
        self::assertSame([
            ['field' => 'title', 'operator' => 'contains', 'value' => 'Smith, John'],
            ['field' => 'body', 'operator' => 'empty', 'value' => ''],
        ], $filters['fieldConditions']);
        self::assertSame([
            ['field' => 'topics', 'targetIds' => [12, 15]],
            ['field' => 'missing', 'targetIds' => []],
        ], $filters['relations']);
    }

    public function testLineItemRowsAreForOrders(): void
    {
        $hasLineItemRows = static fn(string $elementType, array $settings): bool => (new TemplateService())
            ->createTemplateFromRequest(compact('elementType', 'settings'))
            ->hasLineItemRows();

        self::assertTrue($hasLineItemRows('orders', ['lineItemRows' => '1']));
        self::assertTrue($hasLineItemRows('orders', ['lineItemRows' => true]));
        // An imported file can hold any of these.
        foreach (['', false, 'false', '0'] as $off) {
            self::assertFalse($hasLineItemRows('orders', ['lineItemRows' => $off]));
        }
        self::assertFalse($hasLineItemRows('orders', []));
        self::assertFalse($hasLineItemRows('entries', ['lineItemRows' => '1']));
    }

    public function testAnEditInLiteKeepsWhatWasSetUpWithPro(): void
    {
        // Without a running plugin, the edition is Lite.
        $saved = static fn(): ExportTemplate => new ExportTemplate([
            'id' => 1,
            'filters' => ['onlyNewRows' => true],
            'settings' => [
                'queueThreshold' => 50,
                'schedule' => ['enabled' => true, 'frequency' => 'hourly'],
                'delivery' => ['sftp' => ['host' => 'sftp.example.test']],
            ],
        ]);
        $settings = $saved()->settings;
        $service = new TemplateService();

        $template = $service->createTemplateFromRequest(['name' => 'Renamed'], $saved());
        self::assertSame('Renamed', $template->name);
        self::assertTrue($template->exportsOnlyNewRows());
        self::assertSame($settings, array_intersect_key($template->settings, $settings));

        // These two can be turned off in Lite, or the export would never work there.
        $template = $service->createTemplateFromRequest(['filters' => ['onlyNewRows' => ''], 'settings' => ['removeDelivery' => '1']], $saved());
        self::assertFalse($template->exportsOnlyNewRows());
        self::assertSame('', $template->settings['delivery']['sftp']['host']);
        self::assertSame(50, $template->settings['queueThreshold']);
    }

    public function testCompletedOnlyIsForOrders(): void
    {
        $service = new TemplateService();

        self::assertFalse($service->createTemplateFromRequest(['elementType' => 'entries', 'filters' => ['completedOnly' => '1']])->filters['completedOnly']);
        self::assertFalse($service->createTemplateFromRequest(['elementType' => 'orders', 'filters' => ['completedOnly' => ['1']]])->filters['completedOnly']);
    }

    public function testEmailListsAcceptLinesCommasAndSemicolons(): void
    {
        $settings = (new TemplateService())->createTemplateFromRequest([
            'settings' => ['delivery' => ['emailRecipients' => "a@example.test\nb@example.test; \$ACCOUNTANT, a@example.test"]],
        ])->settings;

        self::assertSame(['a@example.test', 'b@example.test', '$ACCOUNTANT'], $settings['delivery']['emailRecipients']);
    }

    public function testReadsTheTimeOfAScheduleFromOneField(): void
    {
        $schedule = static fn(array $schedule): array => (new TemplateService())->createTemplateFromRequest([
            'settings' => ['schedule' => $schedule],
        ])->settings['schedule'];

        $daily = $schedule(['frequency' => 'daily', 'time' => '06:45', 'minute' => '10']);
        self::assertSame([6, 45], [$daily['hour'], $daily['minute']]);

        // An hourly export only has minutes.
        self::assertSame(10, $schedule(['frequency' => 'hourly', 'time' => '06:45', 'minute' => '10'])['minute']);
    }
}
