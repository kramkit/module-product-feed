<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use Magento\Framework\Exception\LocalizedException;

class Google
{
    private const BASE = 'https://merchantapi.googleapis.com/';

    public function __construct(private readonly Http $http, private readonly GoogleAuth $auth)
    {
    }

    public function send(array $connection, string $sku, array $payload): void
    {
        $result = $this->http->json('POST', $this->products($connection) . '/productInputs:insert', $this->auth->token($connection), [
            'query' => ['dataSource' => $this->source($connection)],
            'json' => [
                'offerId' => $sku, 'contentLanguage' => $connection['language'],
                'feedLabel' => $connection['label'], 'productAttributes' => $payload,
            ],
        ]);
        if (($result['offerId'] ?? null) !== $sku || !isset($result['name'])) {
            throw new Failure('invalid_google_insert_response', true, true);
        }
    }

    public function remove(array $connection, string $sku): void
    {
        try {
            $this->http->json('DELETE', $this->products($connection) . '/productInputs/' . $this->identity($connection, $sku),
                $this->auth->token($connection), ['query' => ['dataSource' => $this->source($connection)]]);
        } catch (Failure $failure) {
            if ($failure->httpStatus !== 404) {
                throw $failure;
            }
        }
    }

    public function observe(array $connection, string $sku, array $expected): array
    {
        try {
            $result = $this->http->json('GET', $this->products($connection) . '/products/' . $this->identity($connection, $sku),
                $this->auth->token($connection));
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return ['result' => 'not_found'];
            }
            throw $failure;
        }
        if (($result['offerId'] ?? null) !== $sku) {
            throw new Failure('invalid_google_product_response', true, true);
        }
        $status = $result['productStatus'] ?? [];
        $issues = [];
        foreach (array_slice($status['itemLevelIssues'] ?? [], 0, 30) as $issue) {
            $issues[] = [
                'code' => self::code($issue['code'] ?? null),
                'severity' => self::code($issue['severity'] ?? null),
                'attribute' => self::code($issue['attribute'] ?? null),
            ];
        }
        $destinations = [];
        foreach (array_slice($status['destinationStatuses'] ?? [], 0, 30) as $destination) {
            $destinations[] = [
                'context' => self::code($destination['reportingContext'] ?? null),
                'approved' => count($destination['approvedCountries'] ?? []),
                'pending' => count($destination['pendingCountries'] ?? []),
                'disapproved' => count($destination['disapprovedCountries'] ?? []),
            ];
        }
        $seen = $result['productAttributes'] ?? [];
        $different = [];
        foreach (['availability', 'price', 'salePrice'] as $attribute) {
            if (($seen[$attribute] ?? null) != ($expected[$attribute] ?? null)) {
                $different[] = $attribute;
            }
        }
        $matches = !$different;
        $sourceMatches = ($result['dataSource'] ?? null) === $this->source($connection);
        return [
            'result' => !$sourceMatches ? 'different_source' : ($matches ? 'matches' : 'price_or_stock_differs'),
            'destinations' => $destinations,
            'issues' => $issues, 'different_fields' => $different,
            'truncated' => count($status['itemLevelIssues'] ?? []) > 30 || count($status['destinationStatuses'] ?? []) > 30,
        ];
    }

    public static function repairable(array $seen, mixed $allowed): bool
    {
        if (!is_array($allowed) || ($seen['result'] ?? '') !== 'price_or_stock_differs' || !empty($seen['truncated'])
            || empty($seen['issues']) || !array_sum(array_column($seen['destinations'] ?? [], 'disapproved'))
            || array_sum(array_column($seen['destinations'], 'pending'))) {
            return false;
        }
        $fields = [];
        foreach ($seen['issues'] as $issue) {
            $attribute = match ($issue['attribute'] ?? '') {
                'price' => 'price', 'availability' => 'availability', 'sale_price', 'salePrice' => 'salePrice',
                default => null,
            };
            if ($attribute === null || !in_array($attribute, $seen['different_fields'] ?? [], true)
                || empty($issue['code']) || ($allowed[$issue['code']] ?? null) !== $attribute) {
                return false;
            }
            $fields[] = $attribute;
        }
        return !array_diff($seen['different_fields'], $fields);
    }

    public function insights(array $connection, string $from, string $to): array
    {
        foreach ([$from, $to] as $date) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            ) {
                throw new LocalizedException(__('Use valid YYYY-MM-DD dates for the report.'));
            }
        }
        if ($from > $to || strtotime($to) - strtotime($from) > 366 * 86400) {
            throw new LocalizedException(__('Select a report date range of at most one year.'));
        }
        $body = [
            'query' => "SELECT offer_id, marketing_method, impressions, clicks, click_through_rate "
                . "FROM product_performance_view WHERE date BETWEEN '$from' AND '$to' ORDER BY clicks DESC",
            'pageSize' => 500,
        ];
        $rows = [];
        $seen = [];
        $url = self::BASE . 'reports/v1/accounts/' . $connection['account'] . '/reports:search';
        do {
            $response = $this->http->json('POST', $url, $this->auth->token($connection), ['json' => $body]);
            foreach ($response['results'] ?? [] as $row) {
                $view = $row['productPerformanceView'] ?? [];
                if (!is_string($view['offerId'] ?? null)) {
                    continue;
                }
                $rows[] = [
                    'sku' => $view['offerId'],
                    'marketing_method' => self::code($view['marketingMethod'] ?? null),
                    'impressions' => (string)(int)($view['impressions'] ?? 0),
                    'clicks' => (string)(int)($view['clicks'] ?? 0),
                    'click_through_rate' => (float)($view['clickThroughRate'] ?? 0),
                ];
            }
            $page = $response['nextPageToken'] ?? null;
            if (is_string($page) && isset($seen[$page])) {
                throw new Failure('repeated_google_report_page', true, true);
            }
            if (is_string($page) && $page !== '') {
                $seen[$page] = true;
                $body['pageToken'] = $page;
            }
        } while (!empty($page) && count($seen) < 40);
        return ['from' => $from, 'to' => $to, 'scope' => 'merchant_account', 'truncated' => !empty($page), 'rows' => $rows];
    }

    private function products(array $connection): string
    {
        return self::BASE . 'products/v1/accounts/' . $connection['account'];
    }

    private function source(array $connection): string
    {
        return 'accounts/' . $connection['account'] . '/dataSources/' . $connection['source'];
    }

    private function identity(array $connection, string $sku): string
    {
        $combined = $connection['language'] . '~' . $connection['label'] . '~' . $sku;
        return preg_match('/^[A-Za-z0-9_.-]+$/D', $sku)
            ? $combined : rtrim(strtr(base64_encode($combined), '+/', '-_'), '=');
    }

    public static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $value) ? $value : null;
    }
}
