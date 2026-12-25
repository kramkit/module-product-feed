<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Attribution;

use KramKit\ProductFeed\Model\Attribution\Ledger;
use KramKit\ProductFeed\Model\Attribution\Report;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    public function testRevenueUsesRemainingUnitsAndKeepsBaseCurrenciesSeparate(): void
    {
        $line = [
            'qty_ordered' => '5.0000', 'qty_canceled' => '1.0000', 'qty_refunded' => '1.0000',
            'base_row_total' => '100.0000', 'base_discount_amount' => '10.0000',
            'base_amount_refunded' => '20.0000', 'base_discount_refunded' => '2.0000', 'base_cost' => '7.0000',
        ];
        $report = $this->report([
            ['currency' => 'EUR', 'lines' => [$line]],
            ['currency' => 'GBP', 'lines' => [array_replace($line, ['base_cost' => null])]],
            ['currency' => 'EUR', 'lines' => [array_replace($line, ['qty_refunded' => '4.0000'])]],
        ]);
        $result = $report->run(1, '2026-11-01', '2026-11-05', '12.00', 'EUR');
        self::assertSame(3, $result['deduplicated_clicks']);
        $eur = $result['by_base_currency']->EUR;
        self::assertSame(1, $eur['orders']);
        self::assertSame(3.0, $eur['net_units']);
        self::assertSame(54.0, $eur['net_merchandise_revenue']);
        self::assertSame(21.0, $eur['merchandise_cost']);
        self::assertSame(33.0, $eur['gross_profit']);
        self::assertSame(61.1111, $eur['gross_margin_percent']);
        self::assertSame(4.5, $eur['roas']);
        self::assertSame(21.0, $eur['profit_after_ad_spend']);
        $gbp = $result['by_base_currency']->GBP;
        self::assertSame(54.0, $gbp['net_merchandise_revenue']);
        self::assertNull($gbp['gross_profit']);
        self::assertNull($gbp['gross_margin_percent']);
        self::assertNull($gbp['measured_spend']);
        self::assertNull($gbp['roas']);
        self::assertNull($gbp['profit_after_ad_spend']);
        self::assertSame(1, $gbp['lines_missing_cost']);

        $differentSpend = $report->run(1, '2026-11-01', '2026-11-05', '12.00', 'USD');
        self::assertSame(12.0, $differentSpend['by_base_currency']->USD['measured_spend']);
        self::assertNull($differentSpend['by_base_currency']->USD['roas']);
        self::assertNull($differentSpend['by_base_currency']->USD['profit_after_ad_spend']);
    }

    public function testRecordedZeroSpendIsDistinctFromMissingSpend(): void
    {
        $result = $this->report([])->run(1, '2026-11-01', '2026-11-05', '0', 'EUR');
        self::assertSame(0.0, $result['by_base_currency']->EUR['measured_spend']);
        self::assertNull($result['by_base_currency']->EUR['roas']);
    }

    public function testSpendRequiresItsActualCurrency(): void
    {
        $this->expectException(LocalizedException::class);
        $this->report([])->run(1, '2026-11-01', '2026-11-05', '345.12');
    }

    private function report(array $orders): Report
    {
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('get')->willReturn(['definition' => ['store_id' => 1]]);
        $ledger = $this->createStub(Ledger::class);
        $ledger->method('sales')->willReturn($orders);
        $ledger->method('clicks')->willReturn(3);
        return new Report($profiles, $ledger);
    }
}
