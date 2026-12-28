<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use DateTimeImmutable;
use DateTimeZone;

final class ExportRetentionHelper
{
    public const MAX_DAYS = 3650;

    /** The number of days to keep a file, or null to keep it. */
    public static function normalizeDays(mixed $value): ?int
    {
        $days = is_numeric($value) ? (int)$value : 0;

        return $days > 0 ? min($days, self::MAX_DAYS) : null;
    }

    public static function isExpired(mixed $finishedAt, int $retentionDays, DateTimeImmutable $now): bool
    {
        if ($retentionDays <= 0 || $finishedAt === null || $finishedAt === '') {
            return false;
        }

        try {
            $finished = $finishedAt instanceof \DateTimeInterface
                ? DateTimeImmutable::createFromInterface($finishedAt)
                : new DateTimeImmutable((string)$finishedAt, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            return false;
        }

        return $finished <= $now->modify(sprintf('-%d days', $retentionDays));
    }
}
