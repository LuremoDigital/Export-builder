<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Luremo\DataExportBuilder\services\ScheduleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleServiceTest extends TestCase
{
    public function testNormalizeSettingsDefaultsMissingScheduleKeys(): void
    {
        self::assertSame([
            'enabled' => true,
            'frequency' => 'daily',
            'hour' => 2,
            'minute' => 0,
            'weekdays' => ['mon'],
            'monthDay' => 1,
            'notifyEmails' => [],
        ], (new ScheduleService())->normalizeSettings(['schedule' => ['enabled' => true, 'frequency' => 'yearly', 'weekdays' => ['xyz']]]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string, string}>
     */
    public static function slots(): iterable
    {
        // 2026-03-24 is a Tuesday.
        $daily = ['frequency' => 'daily', 'hour' => 9, 'minute' => 30];
        yield 'daily, before the time' => [$daily, '2026-03-24 08:00', '2026-03-23 09:30', '2026-03-24 09:30'];
        yield 'daily, at the time' => [$daily, '2026-03-24 09:30', '2026-03-24 09:30', '2026-03-25 09:30'];
        yield 'hourly' => [['frequency' => 'hourly', 'minute' => 15], '2026-03-24 00:05', '2026-03-23 23:15', '2026-03-24 00:15'];

        $hourly = ['frequency' => 'hourly', 'minute' => 15];
        yield 'hourly, after the hour that does not exist' => [$hourly, '2026-03-29 03:05', '2026-03-29 01:15', '2026-03-29 03:15'];
        yield 'hourly, at the first moment after it' => [$hourly, '2026-03-29 03:15', '2026-03-29 03:15', '2026-03-29 04:15'];

        $weekly = ['frequency' => 'weekly', 'hour' => 10, 'weekdays' => ['wed', 'fri']];
        yield 'weekly' => [$weekly, '2026-03-24 12:00', '2026-03-20 10:00', '2026-03-25 10:00'];
        yield 'weekly, a week apart' => [['weekdays' => ['tue']] + $weekly, '2026-03-24 09:00', '2026-03-17 10:00', '2026-03-24 10:00'];

        $monthly = ['frequency' => 'monthly', 'hour' => 6, 'monthDay' => 31];
        yield 'monthly on the 31st, in February' => [$monthly, '2026-02-10 12:00', '2026-01-31 06:00', '2026-02-28 06:00'];
        yield 'monthly on the 31st, in a leap year' => [$monthly, '2028-02-29 06:00', '2028-02-29 06:00', '2028-03-31 06:00'];

        // 02:30 does not exist on 2026-03-29 in Amsterdam, and exists twice on 2026-10-25.
        $night = ['frequency' => 'daily', 'hour' => 2, 'minute' => 30];
        yield 'the clock goes forward' => [$night, '2026-03-28 12:00', '2026-03-28 02:30', '2026-03-29 03:30'];
        yield 'the clock goes back' => [$night, '2026-10-25 12:00', '2026-10-25 02:30', '2026-10-26 02:30'];
    }

    #[DataProvider('slots')]
    public function testSlotsBeforeAndAfterAMoment(array $schedule, string $now, string $previous, string $next): void
    {
        $service = new ScheduleService();
        $method = new \ReflectionMethod($service, 'findSlot');
        $settings = $service->normalizeSettings(['schedule' => $schedule]);
        $from = new DateTimeImmutable($now, new DateTimeZone('Europe/Amsterdam'));

        self::assertSame($previous, $method->invoke($service, $settings, $from, false)->format('Y-m-d H:i'));
        self::assertSame($next, $method->invoke($service, $settings, $from, true)->format('Y-m-d H:i'));
    }
}
