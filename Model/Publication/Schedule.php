<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

/** Calendar slots are interpreted in the named zone and persisted as UTC. */
final class Schedule
{
    public static function normalize(array $d): array
    {
        if (!in_array($d['schedule_zone'], DateTimeZone::listIdentifiers(), true)) {
            throw new LocalizedException(__('Select a valid time zone.'));
        }
        $days = array_unique(array_map('trim', explode(',', $d['schedule_days'])));
        if (array_diff($days, ['1', '2', '3', '4', '5', '6', '7'])) {
            throw new LocalizedException(__('Use weekday numbers from 1 for Monday to 7 for Sunday.'));
        }
        sort($days);
        $d['schedule_days'] = implode(',', $days);
        if (($d['schedule_cron'] ?? '') !== '') {
            if ($d['interval_minutes'] || $d['interval'] || $d['schedule_times'] !== '') {
                throw new LocalizedException(__('Turn off both intervals and clear clock times when using cron.'));
            }
            CronExpression::next($d['schedule_cron'], $d['schedule_zone'], time());
        }
        if ($d['schedule_times'] !== '') {
            if ($d['interval_minutes'] || $d['interval']) {
                throw new LocalizedException(__('Turn off both intervals when using specific clock times.'));
            }
            $times = array_unique(array_map('trim', explode(',', $d['schedule_times'])));
            if (count($times) > 24) {
                throw new LocalizedException(__('Choose up to 24 times per day.'));
            }
            foreach ($times as $time) {
                if (!preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time)) {
                    throw new LocalizedException(__('Use 24-hour times such as 06:15,18:30.'));
                }
            }
            sort($times);
            $d['schedule_times'] = implode(',', $times);
        }
        return $d;
    }

    public static function next(array $d, int $now): ?string
    {
        if (($d['schedule_cron'] ?? '') !== '') {
            return CronExpression::next($d['schedule_cron'], $d['schedule_zone'], $now);
        }
        if (empty($d['schedule_times'])) {
            $minutes = $d['interval'] * 60 + ($d['interval_minutes'] ?? 0);
            return $minutes ? gmdate('Y-m-d H:i:s', $now + 60 * $minutes) : null;
        }
        $zone = new DateTimeZone($d['schedule_zone']);
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(12, 0);
        $days = explode(',', $d['schedule_days']);
        for ($offset = 0; $offset <= 14; ++$offset) {
            $date = $today->modify('+' . $offset . ' days');
            if (!in_array($date->format('N'), $days, true)) {
                continue;
            }
            foreach (explode(',', $d['schedule_times']) as $time) {
                $slot = $date->format('Y-m-d') . ' ' . $time;
                $at = new DateTimeImmutable($slot, $zone);
                if ($at->format('Y-m-d H:i') === $slot && $at->getTimestamp() > $now) {
                    return gmdate('Y-m-d H:i:s', $at->getTimestamp());
                }
            }
        }
        throw new LocalizedException(__('Choose a valid future publication slot.'));
    }
}
