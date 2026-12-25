<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Insights;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Attribution\Report as Attribution;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Report
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Attribution $attribution,
        private readonly Config $config,
        private readonly Comparison $comparison,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Manual spend requires one selected profile and amounts scoped to these exact windows. */
    public function run(
        ?int $profileId = null,
        ?array $spend = null,
        ?DateTimeImmutable $now = null,
        bool $alertsOnly = false
    ): array {
        $utc = new DateTimeZone('UTC');
        $today = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($utc)->setTime(0, 0);
        $windows = [
            'previous' => [
                'from' => $today->modify('-14 days')->format('Y-m-d'),
                'through' => $today->modify('-8 days')->format('Y-m-d'),
            ],
            'recent' => [
                'from' => $today->modify('-7 days')->format('Y-m-d'),
                'through' => $today->modify('-1 day')->format('Y-m-d'),
            ],
        ];
        if ($spend !== null) {
            $this->validateSpend($profileId, $spend, $windows['recent']['through']);
        }

        $rows = [];
        foreach ($profileId === null ? $this->profiles->all() : [$this->profiles->get($profileId)] as $profile) {
            if ($alertsOnly && !($profile['definition']['alerts'] ?? 1)) {
                continue;
            }
            $rows[] = $this->profile($profile, $windows, $spend);
        }

        return [
            'windows_utc' => $windows,
            'attribution_window_days' => intdiv(Config::WINDOW, 86400),
            'profiles' => $rows,
        ];
    }

    private function profile(array $profile, array $windows, ?array $spend): array
    {
        $definition = $profile['definition'];
        $id = (int)$profile['id'];
        $store = (int)($definition['store_id'] ?? 0);
        $base = [
            'profile_id' => $id,
            'name' => (string)($definition['name'] ?? ''),
            'store_id' => $store,
            'previous' => null,
            'recent' => null,
            'coverage' => (object)[],
            'signals' => [],
        ];
        try {
            $status = match (true) {
                empty($definition['attribution_enabled']) => 'disabled',
                empty($profile['published_id']) => 'not_published',
                $this->config->store($store) === null => 'collection_unavailable',
                default => null,
            };
            if ($status !== null) {
                return ['status' => $status] + $base;
            }

            foreach ($windows as $period => $window) {
                $report = $this->attribution->run(
                    $id,
                    $window['from'],
                    $window['through'],
                    $spend[$period] ?? null,
                    $spend['currency'] ?? null,
                    $store
                );
                $base[$period] = $this->summarize($report, $spend['currency'] ?? null);
            }

            return $this->comparison->compare($base['previous'], $base['recent']) + $base;
        } catch (\Throwable $error) {
            $this->logger->error('Feed insights could not read attribution.', ['profile_id' => $id, 'exception' => $error]);
            return ['status' => 'unavailable', 'previous' => null, 'recent' => null] + $base;
        }
    }

    private function summarize(array $report, ?string $spendCurrency): array
    {
        $currencies = (array)$report['by_base_currency'];
        $withOrders = array_filter($currencies, static fn(array $total): bool => $total['orders'] > 0);
        $orders = array_sum(array_column($withOrders, 'orders'));
        $clicks = $report['deduplicated_clicks'];
        $currency = count($withOrders) === 1 ? array_key_first($withOrders) : null;
        $matchingSpend = $spendCurrency !== null && $currency === $spendCurrency;
        $totals = array_map(static fn(array $total): array => array_intersect_key($total, [
            'orders' => true, 'net_merchandise_revenue' => true, 'lines_missing_cost' => true,
        ]), $withOrders);

        return [
            'clicks' => $clicks,
            'orders' => $orders,
            'orders_per_100_clicks' => $clicks > 0 ? round($orders / $clicks * 100, 4) : null,
            'currency' => $currency,
            'by_base_currency' => (object)$totals,
            'gross_margin_percent' => $currencies[$currency]['gross_margin_percent'] ?? null,
            'spend_currency' => $spendCurrency,
            'measured_spend' => $currencies[$spendCurrency]['measured_spend'] ?? null,
            'roas' => $matchingSpend ? $currencies[$currency]['roas'] : null,
        ];
    }

    private function validateSpend(?int $profileId, array $spend, string $through): void
    {
        $validAmount = static fn(mixed $amount): bool => is_string($amount)
            && preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?\z/', $amount) === 1;
        if ($profileId === null || !is_string($spend['currency'] ?? null)
            || !preg_match('/\A[A-Z]{3}\z/', $spend['currency'])
            || !$validAmount($spend['recent'] ?? null) || !$validAmount($spend['previous'] ?? null)
            || ($spend['through'] ?? null) !== $through) {
            throw new LocalizedException(__(
                'For one profile, supply both measured spend amounts, their shared currency and the recent period end date (%1 UTC).',
                $through
            ));
        }
    }
}
