<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Insights;

class Comparison
{
    public function compare(array $previous, array $recent): array
    {
        $signals = [];
        $previousClicks = $previous['clicks'];
        $recentClicks = $recent['clicks'];
        $previousOrders = $previous['orders'];
        $recentOrders = $recent['orders'];
        $previousRate = $previous['orders_per_100_clicks'];
        $recentRate = $recent['orders_per_100_clicks'];

        $coverage = [
            'clicks' => $previousClicks >= 30 ? 'assessed' : 'low_baseline_traffic',
            'orders' => $previousOrders >= 5 ? 'assessed' : 'low_baseline_orders',
            'conversion' => $previousOrders >= 5 && $previousClicks >= 30 && $recentClicks >= 30
                ? 'assessed' : 'low_conversion_sample',
            'traffic_without_orders' => $recentClicks >= 50 ? 'assessed' : 'low_recent_traffic',
        ];

        if ($coverage['clicks'] === 'assessed' && $previousClicks - $recentClicks >= 10
            && $recentClicks <= $previousClicks * 0.60) {
            $signals[] = $this->signal('clicks_down', $previousClicks, $recentClicks, 'clicks');
        }
        if ($coverage['traffic_without_orders'] === 'assessed' && $recentOrders === 0) {
            $signals[] = $this->signal('traffic_without_orders', $previousOrders, 0, 'orders');
        } else {
            if ($coverage['orders'] === 'assessed' && $previousOrders - $recentOrders >= 3
                && $recentOrders <= $previousOrders * 0.50) {
                $signals[] = $this->signal('orders_down', $previousOrders, $recentOrders, 'orders');
            }
            if ($coverage['conversion'] === 'assessed' && $previousRate - $recentRate >= 2.0
                && $recentRate <= $previousRate * 0.60) {
                $signals[] = $this->signal('conversion_down', $previousRate, $recentRate, 'orders_per_100_clicks');
            }
        }

        $sameCurrency = $previous['currency'] !== null && $previous['currency'] === $recent['currency'];
        $financialSample = $previousOrders >= 5 && $recentOrders >= 5;
        $previousMargin = $previous['gross_margin_percent'];
        $recentMargin = $recent['gross_margin_percent'];
        $coverage['margin'] = match (true) {
            !$financialSample => 'low_financial_sample',
            !$sameCurrency => 'currency_not_comparable',
            $previousMargin === null || $recentMargin === null => 'margin_unavailable',
            default => 'assessed',
        };
        if ($coverage['margin'] === 'assessed' && $previousMargin - $recentMargin >= 10.0) {
            $signals[] = $this->signal('margin_down', $previousMargin, $recentMargin, 'percent');
        }

        $previousRoas = $previous['roas'];
        $recentRoas = $recent['roas'];
        $coverage['roas'] = match (true) {
            $previous['measured_spend'] === null || $recent['measured_spend'] === null => 'spend_unavailable',
            !$financialSample => 'low_financial_sample',
            !$sameCurrency => 'currency_not_comparable',
            $previousRoas === null || $recentRoas === null => 'spend_not_comparable',
            $previousRoas <= 0.0 => 'roas_baseline_unavailable',
            default => 'assessed',
        };
        if ($coverage['roas'] === 'assessed' && $recentRoas <= $previousRoas * 0.70) {
            $signals[] = $this->signal('roas_down', $previousRoas, $recentRoas, 'multiple');
        }

        return [
            'status' => match (true) {
                $signals !== [] => 'attention',
                $previousClicks === 0 && $recentClicks === 0 && $previousOrders === 0 && $recentOrders === 0
                    => 'no_activity',
                default => $this->coverageStatus($coverage),
            },
            'coverage' => $coverage,
            'signals' => $signals,
        ];
    }

    private function coverageStatus(array $coverage): string
    {
        return in_array('assessed', $coverage, true) ? 'assessed' : 'insufficient_data';
    }

    private function signal(string $code, float|int $previous, float|int $recent, string $unit): array
    {
        [$title, $action] = match ($code) {
            'clicks_down' => [
                __('Recorded clicks fell'),
                __('Check destination approval, product visibility and the latest published feed. Test a destination product link and verify that consented clicks appear.'),
            ],
            'orders_down' => [
                __('Attributed orders fell'),
                __('Review stock, landing-page prices, checkout and recent cancellations or refunds. Recheck as newer clicks have time to convert.'),
            ],
            'conversion_down' => [
                __('Orders per 100 recorded clicks fell'),
                __('Test the landing page and checkout on mobile. Review product price, availability and shipping changes, then recheck as the latest clicks mature.'),
            ],
            'traffic_without_orders' => [
                __('Recorded clicks with no retained attributed orders yet'),
                __('Test a feed landing and checkout with consent in the same browser. Check stock, price and shipping, then review pending checkouts and canceled or refunded orders.'),
            ],
            'margin_down' => [
                __('Gross merchandise margin fell'),
                __('Review the product mix, discounts, refunds and recorded item costs before changing bids or promotions.'),
            ],
            'roas_down' => [
                __('Measured return on ad spend fell'),
                __('Confirm the two spend totals cover the same feed, store, currency and UTC click dates. Review campaign spend and retained sales before changing bids.'),
            ],
            default => throw new \LogicException('Unknown feed signal.'),
        };

        return [
            'code' => $code,
            'title' => (string)$title,
            'next_step' => (string)$action,
            'previous' => is_int($previous) ? $previous : round($previous, 4),
            'recent' => is_int($recent) ? $recent : round($recent, 4),
            'unit' => $unit,
        ];
    }
}
