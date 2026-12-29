<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin as Commerce;
use craft\elements\Address;
use craft\helpers\Db;
use Luremo\DataExportBuilder\events\ExportQueryEvent;
use Luremo\DataExportBuilder\helpers\TableColumnHelper;
use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\services\QueryService;
use yii\base\Event;

final class CommerceAccountingExportTest extends IntegrationTestCase
{
    private const PERIOD = ['dateRange' => 'custom', 'dateField' => 'dateOrdered', 'dateFrom' => '2016-06-15', 'dateTo' => '2016-06-15'];

    private Order $order;
    private Order $cart;

    protected function setUp(): void
    {
        if (!class_exists(Commerce::class) || !Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            self::markTestSkipped('Craft Commerce is not installed.');
        }

        $this->order = $this->createOrder('ACC-' . bin2hex(random_bytes(4)));
        $this->cart = new Order(['number' => bin2hex(random_bytes(16)), 'email' => 'cart@example.test']);
        self::assertTrue(Craft::$app->getElements()->saveElement($this->cart, false));
    }

    protected function tearDown(): void
    {
        foreach ([$this->order ?? null, $this->cart ?? null] as $order) {
            if ($order !== null) {
                Craft::$app->getElements()->deleteElement($order, true);
            }
        }

        parent::tearDown();
    }

    public function testAccountingCsvHasTheExpectedColumnsAndCells(): void
    {
        $golden = file_get_contents(__DIR__ . '/../fixtures/accounting-export-golden.csv');
        $rows = $this->csvRows($this->runExport($this->accountingTemplate(self::PERIOD)));

        self::assertSame($this->order->number, $rows[1][0]);
        $rows[1][0] = 'ACC-1001';
        self::assertSame($this->parseCsv((string)$golden), $rows);
    }

    public function testAPeriodWithoutOrdersGivesOnlyTheHeader(): void
    {
        $rows = $this->csvRows($this->runExport($this->accountingTemplate(['dateFrom' => '2015-01-01', 'dateTo' => '2015-01-01'] + self::PERIOD)));

        self::assertCount(1, $rows);
        self::assertSame('Order Number', $rows[0][0]);
    }

    public function testCompletedOnlyLeavesOutCarts(): void
    {
        $numbers = fn(bool $completedOnly): array => array_column($this->csvRows($this->runExport($this->template([
            'elementType' => 'orders',
            'filters' => ['completedOnly' => $completedOnly],
            'fields' => [['fieldPath' => 'number']],
        ]))), 0);

        self::assertContains($this->cart->number, $numbers(false));
        self::assertNotContains($this->cart->number, $numbers(true));
    }

    public function testABlankRequiredColumnIsReportedOnTheRun(): void
    {
        $run = $this->runExport($this->template([
            'elementType' => 'orders',
            'filters' => self::PERIOD,
            'fields' => [['fieldPath' => 'couponCode', 'columnLabel' => 'Coupon', 'settings' => ['warnWhenBlank' => '1']]],
        ]));

        self::assertStringContainsString('Coupon', (string)$run->errorMessage);
    }

    public function testConditionsOnAnOrder(): void
    {
        $count = fn(array ...$conditions): int => $this->runExport($this->template([
            'elementType' => 'orders',
            'filters' => self::PERIOD + ['fieldConditions' => $conditions],
            'fields' => [['fieldPath' => 'number']],
        ]))->rowCount;
        $rule = static fn(string $field, string $operator, string $value): array => compact('field', 'operator', 'value');

        self::assertSame(1, $count($rule('number', 'contains', substr($this->order->number, 2, 6))));
        self::assertSame(1, $count($rule('couponCode', 'neq', 'SUMMER')));
        self::assertSame(1, $count($rule('totalPrice', 'gt', '40'), $rule('totalPrice', 'lt', '50')));
        self::assertSame(0, $count($rule('totalPrice', 'gt', '48'), $rule('totalPrice', 'lt', '50')));
    }

    public function testEveryProductInAnOrderCanHaveItsOwnRow(): void
    {
        $template = $this->lineItemTemplate(self::PERIOD);
        $expected = [
            ['Order', 'Total', 'SKU', 'Qty', 'Line total'],
            [$this->order->number, '47.19', 'RING-01', '2', '20.00'],
            [$this->order->number, '47.19', 'CHAIN-02', '1', '20.00'],
        ];
        // Commerce decides the order of the line items, so only the pairs count.
        $sorted = static function(array $rows): array {
            sort($rows);

            return $rows;
        };

        self::assertSame($sorted($expected), $sorted($this->csvRows($this->runExport($template))));

        $preview = $this->plugin()->get('exports')->preview($template);
        self::assertSame(2, $preview['total']);
        self::assertSame($sorted(array_slice($expected, 1)), $sorted($preview['rows']));
        self::assertCount(1, $this->plugin()->get('exports')->preview($template, 1)['rows']);

        $rows = $this->plugin()->get('exports')->exportElementQuery(Order::find()->id($this->order->id), $template);
        self::assertSame($sorted(array_slice($expected, 1)), $sorted(array_map(static fn(array $row): array => array_map(strval(...), array_values($row)), $rows)));
    }

    public function testOnlyNewRowsWithARowForEachProduct(): void
    {
        $template = $this->accountingTemplate(self::PERIOD + ['onlyNewRows' => '1']);
        $template->settings['lineItemRows'] = true;

        self::assertGreaterThan(1, $this->runExport($template)->rowCount);
        self::assertSame(0, $this->runExport($template)->rowCount);
    }

    public function testAnOrderWithoutProductsKeepsOneRow(): void
    {
        $run = $this->runExport($this->lineItemTemplate([
            'fieldConditions' => [['field' => 'number', 'operator' => 'eq', 'value' => $this->cart->number]],
        ]));

        self::assertSame(1, $run->rowCount);
        self::assertSame([$this->cart->number, '0.00', '', '', ''], $this->csvRows($run)[1]);
    }

    public function testLineItemRowsHoldNumbersInJson(): void
    {
        $run = $this->runExport($this->lineItemTemplate(self::PERIOD, 'json'));
        $rows = json_decode((string)file_get_contents((string)$run->filePath), true, 512, JSON_THROW_ON_ERROR);

        self::assertEqualsCanonicalizing([1, 2], array_column($rows, 'Qty'));
        self::assertEqualsCanonicalizing(['CHAIN-02', 'RING-01'], array_column($rows, 'SKU'));
    }

    public function testACustomColumnFollowsTheProductOfItsRow(): void
    {
        $template = $this->lineItemTemplate(self::PERIOD);
        $template->fields[] = new ExportField(['fieldPath' => 'custom:1', 'columnLabel' => 'Line', 'sortOrder' => 99, 'settings' => ['template' => '{number}/{lineItems.sku}']]);
        self::assertTrue($this->plugin()->get('templates')->saveTemplate($template));
        $lines = array_map(static fn(array $row): ?string => end($row), array_slice($this->csvRows($this->runExport($template)), 1));

        self::assertEqualsCanonicalizing([$this->order->number . '/CHAIN-02', $this->order->number . '/RING-01'], $lines);
    }

    public function testALimitFromOtherCodeCountsOrdersAndNotProducts(): void
    {
        $limit = static function(ExportQueryEvent $event): void {
            $event->query->orderBy(['elements.id' => SORT_ASC])->limit(1);
        };
        Event::on(QueryService::class, QueryService::EVENT_DEFINE_QUERY, $limit);
        try {
            // The order has two products and is older than the cart, which has none.
            $template = $this->lineItemTemplate(['fieldConditions' => [['field' => 'number', 'operator' => 'notEmpty', 'value' => '']]]);
            $preview = $this->plugin()->get('exports')->preview($template);
            $run = $this->runExport($template);
        } finally {
            Event::off(QueryService::class, QueryService::EVENT_DEFINE_QUERY, $limit);
        }

        self::assertSame(2, $preview['total']);
        self::assertCount(2, $preview['rows']);
        self::assertSame(2, $run->rowCount);
    }

    /** The columns of the order list, exported from that list. */
    public function testEveryColumnOfTheOrderList(): void
    {
        $attributes = array_map(strval(...), array_keys(Craft::$app->getElementSources()->getAvailableTableAttributes(Order::class)));
        $columns = TableColumnHelper::columns(Order::class, '*', $attributes);
        $row = $this->plugin()->get('exports')->exportTableColumns(Order::find()->id($this->order->id), $columns)[0];

        self::assertCount(count($columns), $row);
        self::assertSame($row, array_filter($row, is_scalar(...)));
        self::assertSame((float)$this->order->totalPrice, (float)$row[array_column($columns, 'columnLabel', 'fieldPath')['totalPrice']]);
        self::assertDoesNotMatchRegularExpression('/<(?:div|span|a|svg|craft-)\b/i', implode(' ', $row));
    }

    /** @param array<string, mixed> $filters */
    private function lineItemTemplate(array $filters, string $format = 'csv'): ExportTemplate
    {
        return $this->template([
            'elementType' => 'orders',
            'format' => $format,
            'filters' => $filters,
            'settings' => ['lineItemRows' => '1'],
            'fields' => [
                ['fieldPath' => 'number', 'columnLabel' => 'Order'],
                ['fieldPath' => 'totalPrice', 'columnLabel' => 'Total', 'settings' => ['decimalPlaces' => '2']],
                ['fieldPath' => 'lineItems.sku', 'columnLabel' => 'SKU'],
                ['fieldPath' => 'lineItems.qty', 'columnLabel' => 'Qty'],
                ['fieldPath' => 'lineItems.total', 'columnLabel' => 'Line total', 'settings' => ['decimalPlaces' => '2']],
            ],
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function accountingTemplate(array $filters): ExportTemplate
    {
        $presets = array_column($this->plugin()->get('presets')->getPresetsForElementType('orders'), null, 'handle');

        return $this->template([
            'elementType' => 'orders',
            'filters' => $filters + $presets['commerce-accounting']['filters'],
            'fields' => array_map(static fn(array $field): array => [
                'fieldPath' => $field['path'],
                'columnLabel' => $field['label'],
                'settings' => $field['settings'] ?? [],
            ], $presets['commerce-accounting']['fields']),
        ]);
    }

    private function createOrder(string $number): Order
    {
        $commerce = Commerce::getInstance();
        $elements = Craft::$app->getElements();
        $order = new Order(['number' => $number, 'email' => 'demo@example.test', 'currency' => 'USD', 'paymentCurrency' => 'USD']);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setBillingAddress(new Address([
            'title' => 'Billing',
            'fullName' => 'Ada Lovelace',
            'countryCode' => 'NL',
            'locality' => 'Amsterdam',
        ]));
        self::assertTrue($elements->saveElement($order, false));

        $order->setLineItems(array_map(static fn(array $item) => $commerce->getLineItems()->create($order, [
            'sku' => $item[0],
            'description' => $item[1],
            'qty' => $item[2],
            'price' => $item[3],
            'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
            'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id,
        ], LineItemType::Custom), [['CHAIN-02', 'Gold Chain', 1, 20.0], ['RING-01', 'Silver Ring', 2, 10.0]]));
        $order->setAdjustments(array_map(static fn(array $adjustment) => new OrderAdjustment([
            'type' => $adjustment[0],
            'name' => $adjustment[0],
            'description' => '',
            'amount' => $adjustment[1],
            'orderId' => $order->id,
        ]), [['discount', -5.0], ['shipping', 4.0], ['tax', 8.19]]));
        self::assertTrue($elements->saveElement($order, false));
        // Commerce lists the newest line item first, and these were made in the same second.
        Db::update('{{%commerce_lineitems}}', ['dateCreated' => '2016-06-15 09:00:00'], ['orderId' => $order->id, 'sku' => 'CHAIN-02']);

        $order->isCompleted = true;
        $order->dateOrdered = new \DateTime('2016-06-15 12:00:00');
        $order->orderStatusId = $commerce->getOrderStatuses()->getDefaultOrderStatusId($order->storeId);
        self::assertTrue($elements->saveElement($order, false));

        $gateway = $commerce->getGateways()->getAllGateways()->first();
        self::assertNotNull($gateway);
        $order->gatewayId = $gateway->id;
        $purchase = $this->saveTransaction($order, null, 'purchase', 'success', 'pay_1', 47.19);
        $this->saveTransaction($order, $purchase, 'refund', 'failed', 're_failed', 7.0);
        $this->saveTransaction($order, $purchase, 'refund', 'success', 're_1', 7.0);

        return $order;
    }

    private function saveTransaction(Order $order, ?Transaction $parent, string $type, string $status, string $reference, float $amount): Transaction
    {
        $transactions = Commerce::getInstance()->getTransactions();
        $transaction = $transactions->createTransaction($parent === null ? $order : null, $parent, $type);
        $transaction->status = $status;
        $transaction->reference = $reference;
        $transaction->amount = $transaction->paymentAmount = $amount;
        self::assertTrue($transactions->saveTransaction($transaction));
        Db::update('{{%commerce_transactions}}', ['dateCreated' => Db::prepareDateForDb(new \DateTime('2016-06-20 09:30:00'))], ['id' => $transaction->id]);

        return $transaction;
    }
}
