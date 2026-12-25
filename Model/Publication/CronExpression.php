<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

final class CronExpression
{
    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
    private const DAYS = ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6];

    public static function next(string $expression, string $zone, int $now): string
    {
        $parts = preg_split('/[ \t]+/', strtoupper(trim($expression)));
        if (strlen($expression) > 255 || count($parts) !== 5) {
            throw new LocalizedException(__('Use five cron fields for minute, hour, day, month and weekday.'));
        }
        $minutes = self::field($parts[0], 0, 59);
        $hours = self::field($parts[1], 0, 23);
        $days = self::field($parts[2], 1, 31);
        $months = self::field($parts[3], 1, 12, self::MONTHS);
        $weekdays = self::field($parts[4], 0, 7, self::DAYS);
        $either = !str_starts_with($parts[2], '*') && !str_starts_with($parts[4], '*');
        $tz = new DateTimeZone($zone);
        $local = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
        $date = $local->setTime(12, 0);
        $current = $local->format('H:i');
        // An eight-year gap between leap days is possible across a non-leap century.
        for ($i = 0; $i <= 366 * 8; ++$i, $date = $date->modify('+1 day')) {
            $day = isset($days[(int)$date->format('j')]);
            $weekday = isset($weekdays[(int)$date->format('w')]) || isset($weekdays[(int)$date->format('N')]);
            if (!isset($months[(int)$date->format('n')]) || !($either ? $day || $weekday : $day && $weekday)) {
                continue;
            }
            foreach ($hours as $hour) {
                foreach ($minutes as $minute) {
                    $clock = sprintf('%02d:%02d', $hour, $minute);
                    if ($i === 0 && $clock <= $current) {
                        continue;
                    }
                    $slot = $date->format('Y-m-d') . ' ' . $clock;
                    $at = new DateTimeImmutable($slot, $tz);
                    if ($at->format('Y-m-d H:i') === $slot && $at->getTimestamp() > $now) {
                        return gmdate('Y-m-d H:i:s', $at->getTimestamp());
                    }
                }
            }
        }
        throw new LocalizedException(__('The cron expression has no valid calendar date.'));
    }

    private static function field(string $input, int $min, int $max, array $names = []): array
    {
        $values = [];
        foreach (explode(',', $input) as $part) {
            if (!preg_match('~^(\*|[A-Z]{3}|\d{1,2})(?:-([A-Z]{3}|\d{1,2}))?(?:/(\d{1,2}))?$~D', $part, $m)
                || ($m[1] === '*' && ($m[2] ?? '') !== '')) {
                throw new LocalizedException(__('Use cron numbers, names, lists, ranges and positive steps.'));
            }
            $start = $m[1] === '*' ? $min : ($names[$m[1]] ?? $m[1]);
            $end = ($m[2] ?? '') !== '' ? ($names[$m[2]] ?? $m[2]) : (isset($m[3]) || $m[1] === '*' ? $max : $start);
            $step = (int)($m[3] ?? 1);
            if (!is_numeric($start) || !is_numeric($end) || $start < $min || $end > $max || $end < $start
                || !$step || $step > $max - $min + 1) {
                throw new LocalizedException(__('Check the cron field ranges and step values.'));
            }
            for ($v = (int)$start; $v <= (int)$end; $v += $step) {
                $values[$v] = $v;
            }
        }
        ksort($values);
        return $values;
    }
}
