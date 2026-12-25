<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Publication;

use KramKit\ProductFeed\Model\Publication\Schedule;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class CronExpressionTest extends TestCase
{
    private const PROFILE = [
        'interval' => 0, 'interval_minutes' => 0, 'schedule_times' => '',
        'schedule_zone' => 'UTC', 'schedule_days' => '1,2,3,4,5,6,7',
    ];

    public function testFiveFieldsUseTheNextLocalSlotAndCalendarRules(): void
    {
        foreach ([
            ['*/15 8-18 * * MON-FRI', '2026-05-01 18:45', '2026-05-04 08:00:00'],
            ['45,15 8-18/2 * * *', '2026-05-01 10:45', '2026-05-01 12:15:00'],
            ['5 3 29 Feb *', '2096-02-29 03:05', '2104-02-29 03:05:00'],
            ['0 1 12 * sun', '2026-05-11 15:00', '2026-05-12 01:00:00'],
            ['0 1 12 * 7', '2026-05-13 15:00', '2026-05-17 01:00:00'],
            ['30 2 * * sun', '2026-03-28 23:00', '2026-04-05 00:30:00', 'Europe/Paris'],
            ['* * * * *', '2026-12-31 23:59:59', '2027-01-01 00:00:00'],
        ] as $entry) {
            [$expr, $now, $expected] = $entry;
            $d = Schedule::normalize(['schedule_cron' => $expr, 'schedule_zone' => $entry[3] ?? 'UTC'] + self::PROFILE);
            self::assertSame($expected, Schedule::next($d, strtotime($now . ' UTC')), $expr);
        }
    }

    public function testImpossibleOrAmbiguousSchedulesAreRejected(): void
    {
        foreach (['0', '0 0 * *', '*/0 * * * *', '0 0 31 FEB *', '0 0 * * 8', '0 0 0 * *',
            '60 1 * * *', '2 3 * NOX *', '2 2 * * 5-1', '2 * * * 7,', '*/1 1 * * * *'] as $expr) {
            try {
                Schedule::normalize(['schedule_cron' => $expr] + self::PROFILE);
                self::fail('Accepted ' . $expr);
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
        $this->expectException(LocalizedException::class);
        Schedule::normalize(['schedule_cron' => '* * * * *', 'interval' => 1] + self::PROFILE);
    }
}
