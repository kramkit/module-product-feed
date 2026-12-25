<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

class Meta
{
    public function __construct(private readonly Http $http)
    {
    }

    public function send(array $connection, array $requests): array
    {
        $result = $this->http->json('POST', $this->catalog($connection) . '/items_batch',
            Connection::secret($connection, 'token_env'), ['form_params' => [
                'item_type' => 'PRODUCT_ITEM',
                'allow_upsert' => 'true',
                'requests' => json_encode($requests, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]]);
        $handles = $result['handles'] ?? [];
        if (!is_array($handles)) {
            throw new Failure('invalid_meta_submission_response', true, true, 60);
        }
        $skuSet = array_fill_keys(array_column(array_column($requests, 'data'), 'id'), true);
        $errors = [];
        foreach ($result['validation_status'] ?? [] as $item) {
            if (is_array($item) && !empty($item['errors']) && isset($item['id']) && isset($skuSet[(string)$item['id']])) {
                $errors[(string)$item['id']] = 'meta_validation_error';
            }
        }
        $handle = count($handles) === 1 ? reset($handles) : null;
        if ((!is_string($handle) || !preg_match('/^[A-Za-z0-9_+=\/-]{1,255}$/D', $handle))
            && (count($errors) !== count($requests) || $handles)
        ) {
            throw new Failure('invalid_meta_submission_response', true, true, 60);
        }
        return ['handle' => $handle, 'errors' => $errors];
    }

    public function poll(array $connection, string $handle): array
    {
        $result = $this->http->json('GET', $this->catalog($connection) . '/check_batch_request_status',
            Connection::secret($connection, 'token_env'), ['query' => [
                'handle' => $handle, 'load_ids_of_invalid_requests' => 'true',
            ]]);
        $batch = $result['data'][0] ?? null;
        if (!is_array($batch) || ($batch['handle'] ?? null) !== $handle || !is_string($batch['status'] ?? null)) {
            throw new Failure('invalid_meta_batch_response', true, true);
        }
        $status = strtolower($batch['status']);
        if ($status !== 'finished') {
            return ['state' => in_array($status, ['failed', 'error', 'cancelled'], true) ? 'failed' : 'pending'];
        }
        $errors = [];
        $warnings = [];
        $invalidIds = $batch['ids_of_invalid_requests'] ?? [];
        foreach ($invalidIds as $sku) {
            if (is_string($sku) || is_int($sku)) {
                $errors[(string)$sku] = 'meta_item_rejected';
            }
        }
        $entries = $batch['errors'] ?? [];
        $identified = 0;
        foreach ($entries as $entry) {
            $sku = $entry['id'] ?? null;
            if (is_string($sku) || is_int($sku)) {
                $code = $entry['code'] ?? null;
                $errors[(string)$sku] = is_numeric($code) ? 'meta_' . (int)$code : 'meta_item_rejected';
                ++$identified;
            }
        }
        foreach ($batch['warnings'] ?? [] as $entry) {
            $sku = $entry['id'] ?? null;
            if (is_string($sku) || is_int($sku)) {
                $code = $entry['code'] ?? null;
                $warnings[(string)$sku] = is_numeric($code) ? 'meta_' . (int)$code : 'meta_item_warning';
            }
        }
        return [
            'state' => 'finished',
            'errors' => $errors,
            'warnings' => $warnings,
            'unattributed_errors' => !$invalidIds && $identified < (int)($batch['errors_total_count'] ?? count($entries)),
        ];
    }

    public function observe(array $connection, string $sku, array $expected): array
    {
        $result = $this->http->json('GET', $this->catalog($connection) . '/products',
            Connection::secret($connection, 'token_env'), ['query' => [
                'fields' => 'retailer_id,availability,price,sale_price,currency,review_status,visibility',
                'filter' => json_encode(['retailer_id' => ['eq' => $sku]], JSON_THROW_ON_ERROR),
                'limit' => 2,
            ]]);
        if (!isset($result['data']) || !is_array($result['data'])) {
            throw new Failure('invalid_meta_product_response', true, true);
        }
        foreach ($result['data'] as $item) {
            if (($item['retailer_id'] ?? null) === $sku) {
                $price = $this->money($item['price'] ?? null, $item['currency'] ?? null);
                $sale = $this->money($item['sale_price'] ?? null, $item['currency'] ?? null);
                $matches = $expected['availability'] === ($item['availability'] ?? null)
                    && $expected['price'] === $price
                    && ($expected['sale_price'] === $sale || $expected['sale_price'] === '' && $sale === $price);
                return [
                    'result' => $matches ? 'matches' : 'price_or_stock_differs',
                    'review_status' => Google::code($item['review_status'] ?? null),
                    'visibility' => Google::code($item['visibility'] ?? null),
                ];
            }
        }
        return ['result' => 'not_found'];
    }

    private function catalog(array $connection): string
    {
        return 'https://graph.facebook.com/' . $connection['version'] . '/' . $connection['catalog'];
    }

    private function money(mixed $value, mixed $currency): string
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        if (preg_match('/^\d+\.\d{2} [A-Z]{3}$/D', (string)$value)) {
            return (string)$value;
        }
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            return '';
        }
        if (preg_match('/^\d+\.\d{2}$/D', (string)$value)) {
            return $value . ' ' . $currency;
        }
        if (preg_match('/^\d{1,14}$/D', (string)$value) && (int)$value > 0) {
            $cents = (int)$value;
            return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT) . ' ' . $currency;
        }
        return '';
    }
}
