<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use DateTimeImmutable;
use Luremo\DataExportBuilder\helpers\DateFilterHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateFilterHelperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function ranges(): iterable
    {
        yield 'today' => ['today', '2026-03-31', '2026-03-31', '2026-03-31'];
        yield 'yesterday, over a month' => ['yesterday', '2026-03-01', '2026-02-28', '2026-02-28'];
        yield 'this week on a Sunday' => ['thisWeek', '2026-03-29', '2026-03-23', '2026-03-29'];
        yield 'last week on a Sunday' => ['lastWeek', '2026-03-29', '2026-03-16', '2026-03-22'];
        yield 'last week on a Monday' => ['lastWeek', '2026-03-30', '2026-03-23', '2026-03-29'];
        yield 'last month on the 31st' => ['lastMonth', '2026-03-31', '2026-02-01', '2026-02-28'];
        yield 'last month in January' => ['lastMonth', '2026-01-15', '2025-12-01', '2025-12-31'];
        yield 'this quarter' => ['thisQuarter', '2026-05-31', '2026-04-01', '2026-06-30'];
        yield 'last quarter in January' => ['lastQuarter', '2026-01-31', '2025-10-01', '2025-12-31'];
        yield 'this year' => ['thisYear', '2026-08-31', '2026-01-01', '2026-12-31'];
        yield 'last year' => ['lastYear', '2028-02-29', '2027-01-01', '2027-12-31'];
    }

    #[DataProvider('ranges')]
    public function testRelativeRanges(string $range, string $today, string $from, string $to): void
    {
        $now = new DateTimeImmutable($today . ' 23:59:00');

        self::assertSame(compact('from', 'to'), DateFilterHelper::resolveRange(['dateRange' => $range], $now));
        self::assertSame(
            ['dateRange' => 'custom', 'dateFrom' => $from, 'dateTo' => $to],
            DateFilterHelper::freeze(['dateRange' => $range], $now)
        );
    }

    public function testEveryRangeOptionCanBeResolved(): void
    {
        foreach (DateFilterHelper::rangeOptions() as $option) {
            self::assertSame(['from', 'to'], array_keys(DateFilterHelper::resolveRange(['dateRange' => $option['value']])));
        }
    }

    public function testTemplatesFromBefore2KeepTheirDates(): void
    {
        self::assertSame('custom', DateFilterHelper::normalizeRange(['dateFrom' => '2026-01-01']));
        self::assertSame('', DateFilterHelper::normalizeRange(['dateFrom' => null, 'dateTo' => null]));
        self::assertSame(['from' => '2026-01-01', 'to' => null], DateFilterHelper::resolveRange(['dateFrom' => '2026-01-01']));
    }

    public function testImpossibleDatesAreRejected(): void
    {
        self::assertNull(DateFilterHelper::normalizeDateInput('2026-02-30'));
        self::assertNull(DateFilterHelper::normalizeDateInput('29 February 2026'));
        self::assertSame('2028-02-29', DateFilterHelper::normalizeDateInput('29 February 2028'));
        self::assertNull(DateFilterHelper::normalizeDateInput(['year' => '2026', 'month' => '13', 'day' => '1']));
        self::assertSame('2026-02-28', DateFilterHelper::normalizeDateInput(['date' => '2026-02-28']));
    }
}
