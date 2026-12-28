<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use DateTimeImmutable;
use Luremo\DataExportBuilder\Plugin;
use yii\base\UserException;

final class DateFilterHelper
{
    public const RANGE_CUSTOM = 'custom';

    /** Range handle => label. The empty handle means no date filter. */
    private const RANGES = [
        '' => 'Any time',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'thisWeek' => 'This week',
        'lastWeek' => 'Last week',
        'thisMonth' => 'This month',
        'lastMonth' => 'Last month',
        'thisQuarter' => 'This quarter',
        'lastQuarter' => 'Last quarter',
        'thisYear' => 'This year',
        'lastYear' => 'Last year',
        self::RANGE_CUSTOM => 'Between two dates',
    ];

    /**
     * @return array<int, array{label:string,value:string}>
     */
    public static function rangeOptions(): array
    {
        return array_map(
            static fn(string $value, string $label): array => compact('label', 'value'),
            array_keys(self::RANGES),
            self::RANGES
        );
    }

    /**
     * @param array<string, mixed> $filters
     */
    public static function normalizeRange(array $filters): string
    {
        $range = $filters['dateRange'] ?? null;
        if (is_string($range) && isset(self::RANGES[$range])) {
            return $range;
        }

        // Templates saved before 2.0 only have dates.
        return empty($filters['dateFrom']) && empty($filters['dateTo']) ? '' : self::RANGE_CUSTOM;
    }

    /**
     * Works out the first and last day a filter covers. Weeks start on Monday.
     *
     * @param array<string, mixed> $filters
     * @return array{from:?string,to:?string}
     */
    public static function resolveRange(array $filters, ?DateTimeImmutable $now = null): array
    {
        $range = self::normalizeRange($filters);
        if ($range === self::RANGE_CUSTOM) {
            return [
                'from' => self::normalizeDateInput($filters['dateFrom'] ?? null),
                'to' => self::normalizeDateInput($filters['dateTo'] ?? null),
            ];
        }

        if ($range === '') {
            return ['from' => null, 'to' => null];
        }

        $today = ($now ?? new DateTimeImmutable())->setTime(0, 0);
        $quarterStart = $today->setDate((int)$today->format('Y'), intdiv((int)$today->format('n') - 1, 3) * 3 + 1, 1);

        [$from, $to] = match ($range) {
            'today' => [$today, $today],
            'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
            'thisWeek' => [$today->modify('monday this week'), $today->modify('sunday this week')],
            'lastWeek' => [$today->modify('monday last week'), $today->modify('sunday last week')],
            'thisMonth' => [$today->modify('first day of this month'), $today->modify('last day of this month')],
            'lastMonth' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            'thisQuarter' => [$quarterStart, $quarterStart->modify('+3 months -1 day')],
            'lastQuarter' => [$quarterStart->modify('-3 months'), $quarterStart->modify('-1 day')],
            'thisYear' => [$today->modify('first day of january this year'), $today->modify('last day of december this year')],
            'lastYear' => [$today->modify('first day of january last year'), $today->modify('last day of december last year')],
        };

        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
    }

    /**
     * A period without a usable date would leave out the date filter, and export everything.
     *
     * @param array<string, mixed> $filters
     * @throws UserException
     */
    public static function assertUsable(array $filters): void
    {
        if (self::normalizeRange($filters) !== self::RANGE_CUSTOM) {
            return;
        }

        $dates = array_filter([$filters['dateFrom'] ?? null, $filters['dateTo'] ?? null]);
        if ($dates === []) {
            throw new UserException(Plugin::t('Fill in a start date or an end date for the period.'));
        }

        foreach ($dates as $date) {
            if (self::normalizeDateInput($date) === null) {
                throw new UserException(Plugin::t('“{date}” is not a date that exists. Change the period.', ['date' => (string)$date]));
            }
        }
    }

    /**
     * Replaces a relative range by its dates, so that a retry covers the period of the original run.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function freeze(array $filters, ?DateTimeImmutable $now = null): array
    {
        if (in_array(self::normalizeRange($filters), ['', self::RANGE_CUSTOM], true)) {
            return $filters;
        }

        $dates = self::resolveRange($filters, $now);

        return array_merge($filters, [
            'dateRange' => self::RANGE_CUSTOM,
            'dateFrom' => $dates['from'],
            'dateTo' => $dates['to'],
        ]);
    }

    public static function normalizeDateInput(mixed $value): ?string
    {
        if (is_string($value)) {
            return self::normalizeDateString($value);
        }

        if (!is_array($value)) {
            return null;
        }

        $year = trim((string)($value['year'] ?? ''));
        $month = trim((string)($value['month'] ?? ''));
        $day = trim((string)($value['day'] ?? ''));

        if ($year !== '' && $month !== '' && $day !== '') {
            return checkdate((int)$month, (int)$day, (int)$year)
                ? sprintf('%04d-%02d-%02d', (int)$year, (int)$month, (int)$day)
                : null;
        }

        foreach (self::flattenScalarValues($value) as $candidate) {
            $normalized = self::normalizeDateString($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private static function normalizeDateString(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:\s+\d{2}:\d{2}(?::\d{2})?)?$/', $value, $match) === 1) {
            return checkdate((int)$match[2], (int)$match[3], (int)$match[1]) ? substr($value, 0, 10) : null;
        }

        // PHP turns 29 February into 1 March when the year has none. It only gives a warning.
        $parsed = date_parse($value);
        $timestamp = $parsed['warning_count'] + $parsed['error_count'] === 0 ? strtotime($value) : false;

        return $timestamp !== false ? date('Y-m-d', $timestamp) : null;
    }

    /**
     * @return string[]
     */
    private static function flattenScalarValues(array $value): array
    {
        $results = [];

        array_walk_recursive($value, static function (mixed $item) use (&$results): void {
            if (is_scalar($item) || $item instanceof \Stringable) {
                $results[] = (string)$item;
            }
        });

        return $results;
    }
}
