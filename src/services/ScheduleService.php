<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\services;

use Craft;
use craft\base\Component;
use craft\helpers\Db;
use DateTimeImmutable;
use DateTimeZone;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\records\ExportTemplateRecord;

final class ScheduleService extends Component
{
    public const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    private const FREQUENCIES = ['hourly', 'daily', 'weekly', 'monthly'];

    /** Cron may be a little late before the control panel says that it is not running. */
    private const OVERDUE_AFTER = '-15 minutes';

    /**
     * @return array{enabled:bool,frequency:string,hour:int,minute:int,weekdays:array<int,string>,monthDay:int,notifyEmails:array<int,string>}
     */
    public function normalizeSettings(array $settings): array
    {
        $schedule = is_array($settings['schedule'] ?? null) ? $settings['schedule'] : [];
        $weekdays = is_array($schedule['weekdays'] ?? null) ? $schedule['weekdays'] : [];

        return [
            'enabled' => (bool)($schedule['enabled'] ?? false),
            'frequency' => in_array($schedule['frequency'] ?? null, self::FREQUENCIES, true) ? $schedule['frequency'] : 'daily',
            'hour' => max(0, min(23, (int)($schedule['hour'] ?? 2))),
            'minute' => max(0, min(59, (int)($schedule['minute'] ?? 0))),
            'weekdays' => array_values(array_intersect(self::WEEKDAYS, $weekdays)) ?: ['mon'],
            'monthDay' => max(1, min(31, (int)($schedule['monthDay'] ?? 1))),
            'notifyEmails' => array_values(array_filter(
                is_array($schedule['notifyEmails'] ?? null) ? $schedule['notifyEmails'] : [],
                static fn(mixed $email): bool => is_string($email) && $email !== ''
            )),
        ];
    }

    public function isDue(ExportTemplate $template, ?DateTimeImmutable $now = null): bool
    {
        $settings = $this->activeSettings($template);
        if ($settings === null) {
            return false;
        }

        $slot = $this->findSlot($settings, $now ?? $this->now(), false);

        return $template->lastScheduledSlot === null || $template->lastScheduledSlot < $slot;
    }

    /**
     * Whether a scheduled moment passed without a run, which means that cron does not call the scheduler.
     */
    public function isOverdue(ExportTemplate $template): bool
    {
        return $template->lastScheduledSlot !== null && $this->isDue($template, $this->now()->modify(self::OVERDUE_AFTER));
    }

    public function getNextRunDate(ExportTemplate $template, ?DateTimeImmutable $from = null): ?DateTimeImmutable
    {
        $settings = $this->activeSettings($template);

        return $settings !== null ? $this->findSlot($settings, $from ?? $this->now(), true) : null;
    }

    /**
     * Queues every export that is due. One export that cannot be queued does not hold up the others.
     *
     * @return array{queued:int,failed:int}
     */
    public function enqueueDueScheduledTemplates(): array
    {
        $result = ['queued' => 0, 'failed' => 0];

        foreach (Plugin::$plugin->get('templates')->getAllTemplates(includeFields: true) as $template) {
            if (!$this->isDue($template)) {
                continue;
            }

            // No transaction: a fast queue worker would look for a run that is not there yet.
            if (!$this->claimLatestSlot($template)) {
                continue;
            }

            try {
                Plugin::$plugin->get('exports')->runTemplate($template, null, true);
                $result['queued']++;
            } catch (\Throwable $exception) {
                Craft::error($exception, 'data-export-builder');
                $result['failed']++;
                // Give the moment back, so that the next call tries again.
                ExportTemplateRecord::updateAll(
                    ['lastScheduledSlot' => $template->lastScheduledSlot !== null ? Db::prepareDateForDb($template->lastScheduledSlot) : null],
                    ['id' => $template->id]
                );
            }
        }

        return $result;
    }

    /** Only one of two schedulers that run at the same time gets the slot. */
    private function claimLatestSlot(ExportTemplate $template): bool
    {
        $slot = Db::prepareDateForDb($this->findSlot($this->normalizeSettings($template->settings), $this->now(), false));

        return ExportTemplateRecord::updateAll(
            ['lastScheduledSlot' => $slot],
            ['and', ['id' => $template->id], ['or', ['lastScheduledSlot' => null], ['<', 'lastScheduledSlot', $slot]]]
        ) === 1;
    }

    private function activeSettings(ExportTemplate $template): ?array
    {
        $settings = $this->normalizeSettings($template->settings);

        return $settings['enabled'] && CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_SCHEDULES) ? $settings : null;
    }

    /**
     * Finds the first scheduled moment after $from, or the last one up to and including it.
     */
    private function findSlot(array $settings, DateTimeImmutable $from, bool $next): DateTimeImmutable
    {
        if ($settings['frequency'] === 'hourly') {
            return $this->findHourlySlot($settings['minute'], $from, $next);
        }

        // Noon exists on every day, also when the clock changes.
        $cursor = $from->setTime(12, 0);

        while (true) {
            $slot = $cursor->setTime($settings['hour'], $settings['minute']);
            if (($next ? $slot > $from : $slot <= $from) && $this->isScheduledDay($settings, $slot)) {
                return $slot;
            }

            $cursor = $cursor->modify($next ? '+1 day' : '-1 day');
        }
    }

    /**
     * Counts in seconds, because an hour on the clock can be missing or come twice when the clock changes.
     */
    private function findHourlySlot(int $minute, DateTimeImmutable $from, bool $next): DateTimeImmutable
    {
        $slot = $from->getTimestamp() + ($minute - (int)$from->format('i')) * 60 - (int)$from->format('s');
        if ($next && $slot <= $from->getTimestamp()) {
            $slot += 3600;
        } elseif (!$next && $slot > $from->getTimestamp()) {
            $slot -= 3600;
        }

        return $from->setTimestamp($slot);
    }

    private function isScheduledDay(array $settings, DateTimeImmutable $date): bool
    {
        return match ($settings['frequency']) {
            'weekly' => in_array(strtolower($date->format('D')), $settings['weekdays'], true),
            // Day 31 means the last day in a shorter month.
            'monthly' => (int)$date->format('j') === min($settings['monthDay'], (int)$date->format('t')),
            default => true,
        };
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(Craft::$app?->getTimeZone() ?: date_default_timezone_get()));
    }
}
