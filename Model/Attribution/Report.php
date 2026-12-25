<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;

class Report
{
    public function __construct(private readonly Profiles $profiles, private readonly Ledger $ledger)
    {
    }

    /** Dates are inclusive UTC click dates. Spend refers to that same profile, store and period. */
    public function run(
        int $profileId,
        string $from,
        string $to,
        ?string $spend = null,
        ?string $currency = null,
        ?int $store = null
    ): array {
        $profile = $this->profiles->get($profileId);
        $store ??= (int)$profile['definition']['store_id'];
        $start = $this->date($from);
        $end = $this->date($to);
        if ($store < 1 || $start > $end || $start->diff($end)->days >= 366) {
            throw new LocalizedException(__('Choose a valid store and a date range of at most 366 days.'));
        }
        if (($spend === null) !== ($currency === null)
            || ($spend !== null && (!preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?\z/', $spend)
                || !preg_match('/\A[A-Z]{3}\z/', $currency)))) {
            throw new LocalizedException(__('Supply measured spend and its three-letter currency together.'));
        }

        $totals = [];
        $until = $end->modify('+1 day')->format('Y-m-d');
        foreach ($this->ledger->sales($profileId, $store, $from . ' 00:00:00', $until . ' 00:00:00') as $order) {
            $code = $order['currency'];
            if (!is_string($code) || !preg_match('/\A[A-Z]{3}\z/', $code)) {
                throw new LocalizedException(__('An attributed order has no valid base currency.'));
            }
            $converted = false;
            foreach ($order['lines'] as $line) {
                $net = Line::totals($line);
                if ($net['units'] <= 0.0) {
                    continue;
                }
                $totals[$code] ??= $this->emptyTotals();
                $converted = true;
                $totals[$code]['units'] += $net['units'];
                $totals[$code]['revenue'] += $net['revenue'];
                if ($net['cost'] === null) {
                    ++$totals[$code]['lines_missing_cost'];
                } else {
                    $totals[$code]['known_cost'] += $net['cost'];
                }
            }
            if ($converted) {
                ++$totals[$code]['orders'];
            }
        }

        $comparableSpend = $currency === null || !$totals || isset($totals[$currency]);
        if ($currency !== null) {
            $totals[$currency] ??= $this->emptyTotals();
        }
        ksort($totals);
        $currencies = [];
        foreach ($totals as $code => $total) {
            $revenue = $total['revenue'];
            $hasCost = $total['lines_missing_cost'] === 0;
            $cost = $hasCost ? $total['known_cost'] : null;
            $grossProfit = $cost === null ? null : $revenue - $cost;
            $paid = $currency === $code ? (float)$spend : null;
            $currencies[$code] = [
                'orders' => $total['orders'],
                'net_units' => round($total['units'], 4),
                'net_merchandise_revenue' => round($revenue, 4),
                'known_merchandise_cost' => round($total['known_cost'], 4),
                'lines_missing_cost' => $total['lines_missing_cost'],
                'merchandise_cost' => $cost === null ? null : round($cost, 4),
                'gross_profit' => $grossProfit === null ? null : round($grossProfit, 4),
                'gross_margin_percent' => $grossProfit !== null && $revenue > 0.0
                    ? round($grossProfit / $revenue * 100, 4) : null,
                'measured_spend' => $paid,
                'roas' => $comparableSpend && $paid !== null && $paid > 0.0 ? round($revenue / $paid, 4) : null,
                'profit_after_ad_spend' => $comparableSpend && $paid !== null && $grossProfit !== null
                    ? round($grossProfit - $paid, 4) : null,
            ];
        }
        return [
            'profile_id' => $profileId,
            'store_id' => $store,
            'first_click_day_utc' => $from,
            'last_click_day_utc' => $to,
            'attribution_window_days' => intdiv(Config::WINDOW, 86400),
            'deduplicated_clicks' => $this->ledger->clicks($profileId, $store, $from, $to),
            'by_base_currency' => (object)$currencies,
        ];
    }

    private function date(string $value): DateTimeImmutable
    {
        $date = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC')) : false;
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new LocalizedException(__('Enter dates in YYYY-MM-DD format.'));
        }
        return $date;
    }

    private function emptyTotals(): array
    {
        return ['orders' => 0, 'units' => 0.0, 'revenue' => 0.0, 'known_cost' => 0.0, 'lines_missing_cost' => 0];
    }
}
