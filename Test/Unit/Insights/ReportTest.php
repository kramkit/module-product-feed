<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Insights;

use DateTimeImmutable;
use KramKit\ProductFeed\Console\Insights;
use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Attribution\Report as Attribution;
use KramKit\ProductFeed\Model\Insights\Comparison;
use KramKit\ProductFeed\Model\Insights\Report;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class ReportTest extends TestCase
{
    public function testDateBoundariesUseCompleteUtcWeeksAndKeepOrdersInTheirClickCohorts(): void
    {
        $profile = $this->profile(7);
        $source = $this->createMock(Attribution::class);
        $source->expects(self::exactly(2))->method('run')->willReturnMap([
            [7, '2026-03-22', '2026-03-28', null, null, 2, $this->week(120, ['EUR' => $this->sales(12)])],
            [7, '2026-03-29', '2026-04-04', null, null, 2, $this->week(70, ['EUR' => $this->sales(5, 20.0)])],
        ]);
        $result = $this->report([$profile], $source)->run(7, now: new DateTimeImmutable('2026-04-04T22:05:00-04:00'));
        $row = $result['profiles'][0];

        self::assertSame('2026-04-04', $result['windows_utc']['recent']['through']);
        self::assertSame('2026-03-28', $result['windows_utc']['previous']['through']);
        self::assertSame(30, $result['attribution_window_days']);
        self::assertSame(7.1429, $row['recent']['orders_per_100_clicks']);
        self::assertSame(['clicks_down', 'orders_down', 'margin_down'], array_column($row['signals'], 'code'));
        self::assertSame('spend_unavailable', $row['coverage']['roas']);
    }

    public function testLowEvidenceZeroActivityAndTrafficWithoutOrdersAreDistinct(): void
    {
        $profiles = [$this->profile(1), $this->profile(2), $this->profile(3)];
        $source = $this->createStub(Attribution::class);
        $source->method('run')->willReturnCallback(
            fn(int $id, string $from): array => $this->week(match ($id) {
                1 => 0,
                2 => 9,
                3 => $from === '2026-03-29' ? 50 : 20,
            })
        );

        $rows = $this->report($profiles, $source)->run(now: new DateTimeImmutable('2026-04-05T00:00:00Z'))['profiles'];

        self::assertSame(['no_activity', 'insufficient_data', 'attention'], array_column($rows, 'status'));
        self::assertSame([], $rows[0]['signals']);
        self::assertSame([], $rows[1]['signals']);
        self::assertSame(['traffic_without_orders'], array_column($rows[2]['signals'], 'code'));
        self::assertSame(0, $rows[2]['recent']['orders']);
    }

    public function testConversionDropsWithoutSuppressingTheMeasuredOrderDecline(): void
    {
        $source = $this->createStub(Attribution::class);
        $source->method('run')->willReturnOnConsecutiveCalls(
            $this->week(100, ['USD' => $this->sales(10)]),
            $this->week(100, ['USD' => $this->sales(4)])
        );

        $row = $this->report([$this->profile(1)], $source)->run(1)['profiles'][0];

        self::assertSame(['orders_down', 'conversion_down'], array_column($row['signals'], 'code'));
        self::assertSame('low_financial_sample', $row['coverage']['margin']);
        self::assertSame(4.0, $row['recent']['orders_per_100_clicks']);
    }

    public function testFinancialEvidenceRejectsMixedCurrenciesAndIncompleteCosts(): void
    {
        $source = $this->createStub(Attribution::class);
        $source->method('run')->willReturnOnConsecutiveCalls(
            $this->week(80, ['EUR' => $this->sales(8)]),
            $this->week(80, ['EUR' => $this->sales(6), 'USD' => $this->sales(2)]),
            $this->week(80, ['EUR' => $this->sales(8)]),
            $this->week(80, ['EUR' => $this->sales(8, null)])
        );

        $rows = $this->report([$this->profile(1), $this->profile(2)], $source)->run()['profiles'];

        self::assertSame(['EUR', 'USD'], array_keys((array)$rows[0]['recent']['by_base_currency']));
        self::assertSame('currency_not_comparable', $rows[0]['coverage']['margin']);
        self::assertSame('margin_unavailable', $rows[1]['coverage']['margin']);
        self::assertSame([], array_merge($rows[0]['signals'], $rows[1]['signals']));
    }

    public function testRoasRequiresVerifiedSpendOnBothMatchingPeriods(): void
    {
        $source = $this->createMock(Attribution::class);
        $source->expects(self::exactly(2))->method('run')->willReturnMap([
            [7, '2026-03-22', '2026-03-28', '100', 'EUR', 2, $this->week(100, ['EUR' => $this->sales(8, 35.0, 100.0, 4.5)])],
            [7, '2026-03-29', '2026-04-04', '150', 'EUR', 2, $this->week(100, ['EUR' => $this->sales(8, 35.0, 150.0, 3.0)])],
        ]);

        $row = $this->report([$this->profile(7)], $source)->run(
            7,
            ['recent' => '150', 'previous' => '100', 'currency' => 'EUR', 'through' => '2026-04-04'],
            new DateTimeImmutable('2026-04-05T00:00:00Z')
        )['profiles'][0];

        self::assertSame(['roas_down'], array_column($row['signals'], 'code'));
        self::assertSame(3.0, $row['recent']['roas']);
    }

    public function testStaleSpendFailsBeforeReadingProfiles(): void
    {
        $profiles = $this->createMock(Profiles::class);
        $profiles->expects(self::never())->method('get');
        $source = $this->createStub(Attribution::class);
        $report = new Report($profiles, $source, $this->createStub(Config::class), new Comparison(), new NullLogger());

        $this->expectException(LocalizedException::class);
        $report->run(
            1,
            ['recent' => '100', 'previous' => '100', 'currency' => 'EUR', 'through' => '2026-04-03'],
            new DateTimeImmutable('2026-04-05T00:00:00Z')
        );
    }

    public function testUnavailableProfilesLeaveTheRemainingReportUsable(): void
    {
        $source = $this->createMock(Attribution::class);
        $source->expects(self::exactly(3))->method('run')->willReturnCallback(function (int $id): array {
            if ($id === 1) {
                throw new \RuntimeException('read failed');
            }
            return $this->week(6);
        });
        $profiles = [
            $this->profile(1), $this->profile(2),
            $this->profile(3, ['attribution_enabled' => 0]),
            array_replace($this->profile(4), ['published_id' => null]),
            $this->profile(5, ['store_id' => 3]),
        ];

        $rows = $this->report($profiles, $source)->run()['profiles'];

        self::assertSame(
            ['unavailable', 'insufficient_data', 'disabled', 'not_published', 'collection_unavailable'],
            array_column($rows, 'status')
        );
        self::assertNull($rows[0]['recent']);
    }

    public function testCliWritesJsonForOneProfileAllProfilesAndInputErrors(): void
    {
        $source = $this->createStub(Attribution::class);
        $source->method('run')->willReturn($this->week(0));
        $command = new CommandTester(new Insights($this->report([$this->profile(1), $this->profile(2)], $source)));

        self::assertSame(0, $command->execute([]));
        self::assertSame([1, 2], array_column(json_decode($command->getDisplay(), true)['profiles'], 'profile_id'));
        self::assertSame(0, $command->execute(['profile' => '2']));
        self::assertSame([2], array_column(json_decode($command->getDisplay(), true)['profiles'], 'profile_id'));
        self::assertSame(1, $command->execute(['profile' => '0']));
        self::assertArrayHasKey('error', json_decode($command->getDisplay(), true));
    }

    private function report(array $rows, Attribution $source): Report
    {
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('all')->willReturn($rows);
        $profiles->method('get')->willReturnCallback(static fn(int $id): array => array_column($rows, null, 'id')[$id]);
        $config = $this->createStub(Config::class);
        $config->method('store')->willReturnMap([[2, ['cookie' => 'consent', 'value' => 'yes']], [3, null]]);
        return new Report($profiles, $source, $config, new Comparison(), new NullLogger());
    }

    private function profile(int $id, array $definition = []): array
    {
        return [
            'id' => $id, 'published_id' => 42,
            'definition' => $definition + ['attribution_enabled' => 1, 'store_id' => 2, 'name' => 'Feed ' . $id],
        ];
    }

    private function week(int $clicks, array $sales = []): array
    {
        return ['deduplicated_clicks' => $clicks, 'by_base_currency' => (object)$sales];
    }

    private function sales(int $orders, ?float $margin = 35.0, ?float $spend = null, ?float $roas = null): array
    {
        return [
            'orders' => $orders, 'gross_margin_percent' => $margin, 'measured_spend' => $spend, 'roas' => $roas,
            'net_merchandise_revenue' => 450.0, 'lines_missing_cost' => (int)($margin === null),
        ];
    }
}
