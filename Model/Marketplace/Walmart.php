<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;

class Walmart implements Adapter
{
    private const API = 'https://marketplace.walmartapis.com/v3';
    private const MART = 'WALMART_US';
    private const MARKET = 'us';
    private const CURRENCY = 'USD';
    private const CLIENT_KEYS = ['client_id_env', 'client_secret_env'];

    private array $tokens = [];

    public function __construct(private readonly Http $http)
    {
    }

    public function identity(array $settings): array
    {
        $account = $settings['account'] ?? null;
        $node = $settings['ship_node'] ?? null;
        if (!is_string($account) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $account)
            || !is_string($node) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $node)
            || ($settings['market'] ?? self::MARKET) !== self::MARKET
            || ($settings['currency'] ?? self::CURRENCY) !== self::CURRENCY
        ) {
            throw new Failure('invalid_walmart_destination', false, true);
        }
        if (array_key_exists('channel_type', $settings)
            && (!is_string($settings['channel_type']) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $settings['channel_type']))
        ) {
            throw new Failure('invalid_walmart_channel_type', false, true);
        }
        $oauthKeys = [...self::CLIENT_KEYS, 'refresh_token_env'];
        $keys = array_key_exists('refresh_token_env', $settings) ? $oauthKeys : self::CLIENT_KEYS;
        if (array_key_exists('token_env', $settings)) {
            if (array_intersect_key($settings, array_flip($oauthKeys))) {
                throw new Failure('invalid_walmart_credential_settings', false, true);
            }
            $keys = ['token_env'];
        }
        foreach ($keys as $key) {
            if (!is_string($settings[$key] ?? null) || !preg_match('/^[A-Z_][A-Z0-9_]{0,79}$/D', $settings[$key])) {
                throw new Failure('invalid_walmart_credential_settings', false, true);
            }
        }
        return ['account' => $account, 'market' => self::MARKET, 'currency' => self::CURRENCY, 'ship_node' => $node];
    }

    public function plan(array $settings, array $row): array
    {
        $destination = $this->identity($settings);
        $offer = Offer::values($row, self::CURRENCY);
        if (!in_array($row['warehouse_id'] ?? '', ['', $destination['ship_node']], true)) {
            throw new Failure('invalid_walmart_ship_node');
        }
        return $offer + $destination + ['payload' => [
            'price' => [
                'sku' => $offer['sku'],
                'pricing' => [[
                    'currentPriceType' => 'BASE',
                    'currentPrice' => ['currency' => self::CURRENCY, 'amount' => (float)$offer['amount']],
                ]],
            ],
            'inventory' => ['inventories' => ['nodes' => [[
                'shipNode' => $destination['ship_node'],
                'inputQty' => ['unit' => 'EACH', 'amount' => $offer['quantity']],
            ]]]],
        ]];
    }

    public function apply(array $settings, array $plan): ?string
    {
        $plan = $this->checkedPlan($settings, $plan);
        $token = $this->token($settings);
        $sku = $plan['sku'];
        $node = $plan['ship_node'];
        $price = $this->price($settings, $sku, $token);
        $quantity = $this->quantity($settings, $sku, $node, $token);
        if ($price === null || !str_ends_with($price, ' ' . self::CURRENCY) || $quantity === null) {
            throw new Failure('walmart_existing_offer_required');
        }
        $result = $this->request($settings, $token, 'PUT', '/price', ['json' => $plan['payload']['price']]);
        $receipt = $result['ItemPriceResponse'] ?? null;
        if (!is_array($receipt) || ($receipt['sku'] ?? null) !== $sku || ($receipt['mart'] ?? null) !== self::MART
            || !is_string($receipt['message'] ?? null) || trim($receipt['message']) === ''
        ) {
            throw new Failure('invalid_walmart_price_response', true);
        }
        $this->checkErrors($receipt);
        if (isset($receipt['status']) && !in_array($receipt['status'], ['Success', 'Accepted'], true)) {
            throw new Failure('walmart_price_rejected');
        }
        $result = $this->request($settings, $token, 'PUT', '/inventories/' . rawurlencode($sku), [
            'json' => $plan['payload']['inventory'],
        ]);
        $this->checkInventoryResponse($result, $sku, $node);
        return null;
    }

    private function checkInventoryResponse(array $result, string $sku, string $node): void
    {
        $receipt = $this->node($result, $sku, $node);
        if (!is_string($receipt['status'] ?? null)) {
            throw new Failure('invalid_walmart_inventory_response', true);
        }
        if ($receipt['status'] !== 'Success') {
            throw new Failure('walmart_inventory_rejected');
        }
    }

    public function observe(array $settings, array $plan, ?string $operation = null): array
    {
        $plan = $this->checkedPlan($settings, $plan);
        $token = $this->token($settings);
        $price = $this->price($settings, $plan['sku'], $token);
        $quantity = $this->quantity($settings, $plan['sku'], $plan['ship_node'], $token);
        return [
            'matched' => $price === $plan['price'] && $quantity === $plan['quantity'],
            'price' => $price,
            'quantity' => $quantity,
        ];
    }

    public function api(array $settings, string $method, string $path, array $options = []): array
    {
        $this->identity($settings);
        return $this->request($settings, $this->token($settings), $method, $path, $options);
    }

    public function inventoryQuantity(array $settings, string $sku): ?int
    {
        $destination = $this->identity($settings);
        return $this->quantity($settings, $sku, $destination['ship_node'], $this->token($settings));
    }

    public function writeInventory(array $settings, string $sku, int $quantity): void
    {
        $node = $this->identity($settings)['ship_node'];
        $payload = ['inventories' => ['nodes' => [[
            'shipNode' => $node,
            'inputQty' => ['unit' => 'EACH', 'amount' => $quantity],
        ]]]];
        $response = $this->request($settings, $this->token($settings), 'PUT', '/inventories/' . rawurlencode($sku), ['json' => $payload]);
        $this->checkInventoryResponse($response, $sku, $node);
    }

    private function checkedPlan(array $settings, array $plan): array
    {
        $expected = $this->plan($settings, [
            'id' => $plan['sku'] ?? null,
            'price' => $plan['price'] ?? null,
            'quantity' => $plan['quantity'] ?? null,
        ]);
        foreach (['account', 'market', 'currency', 'ship_node', 'sku', 'price', 'quantity'] as $key) {
            if (($plan[$key] ?? null) !== $expected[$key]) {
                throw new Failure('invalid_walmart_offer_plan');
            }
        }
        return $expected;
    }

    private function price(array $settings, string $sku, string $token): ?string
    {
        $result = $this->request($settings, $token, 'GET', '/items/' . rawurlencode($sku), [
            'query' => ['productIdType' => 'SKU'],
        ]);
        $matches = $this->matches($result['ItemResponse'] ?? null, 'sku', $sku);
        if ($matches === null || ($matches['mart'] ?? null) !== self::MART) {
            return null;
        }
        $this->checkErrors($matches);
        $price = $matches['price'] ?? null;
        return Offer::money($price['amount'] ?? null, $price['currency'] ?? null);
    }

    private function quantity(array $settings, string $sku, string $node, string $token): ?int
    {
        $result = $this->request($settings, $token, 'GET', '/inventories/' . rawurlencode($sku), [
            'query' => ['shipNode' => $node],
        ]);
        $stock = $this->node($result, $sku, $node)['inputQty'] ?? null;
        return ($stock['unit'] ?? null) === 'EACH' ? Offer::quantity($stock['amount'] ?? null) : null;
    }

    private function node(array $result, string $sku, string $node): ?array
    {
        if (($result['sku'] ?? null) !== $sku) {
            throw new Failure('invalid_walmart_inventory_response', true);
        }
        $match = $this->matches($result['nodes'] ?? null, 'shipNode', $node);
        if ($match !== null) {
            $this->checkErrors($match);
        }
        return $match;
    }

    private function matches(mixed $entries, string $key, string $value): ?array
    {
        if (!is_array($entries) || !array_is_list($entries) || array_filter($entries, 'is_array') !== $entries) {
            throw new Failure('invalid_walmart_item_response', true);
        }
        $matches = array_values(array_filter($entries, static fn(array $entry): bool => ($entry[$key] ?? null) === $value));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function request(array $settings, string $token, string $method, string $path, array $options): array
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new Failure('invalid_walmart_request_path', false, true);
        }
        $options['headers'] = $this->headers($settings) + ['WM_SEC.ACCESS_TOKEN' => $token];
        $result = $this->http->json($method, self::API . $path, null, $options);
        $this->checkErrors($result);
        return $result;
    }

    private function checkErrors(array $result): void
    {
        if (!empty($result['error']) || !empty($result['errors']) || !empty($result['errorCode'])) {
            throw new Failure('walmart_item_rejected');
        }
    }

    private function headers(array $settings): array
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $headers = [
            'WM_MARKET' => self::MARKET,
            'WM_GLOBAL_VERSION' => '3.1',
            'WM_QOS.CORRELATION_ID' => $uuid,
            'WM_SVC.NAME' => 'Walmart Marketplace',
        ];
        if (isset($settings['channel_type'])) {
            $headers['WM_CONSUMER.CHANNEL.TYPE'] = $settings['channel_type'];
        }
        return $headers;
    }

    private function token(array $settings): string
    {
        if (isset($settings['token_env'])) {
            $token = Connection::secret($settings, 'token_env');
        } else {
            $client = Connection::secret($settings, 'client_id_env');
            $secret = Connection::secret($settings, 'client_secret_env');
            $refresh = isset($settings['refresh_token_env']) ? Connection::secret($settings, 'refresh_token_env') : null;
            if (str_contains($client, ':')) {
                throw new Failure('invalid_walmart_credential', false, true);
            }
            $key = hash('sha256', implode("\0", [$settings['account'], $client, $secret, $refresh ?? '']));
            if (($this->tokens[$key]['expires'] ?? 0) > time()) {
                return $this->tokens[$key]['value'];
            }
            $headers = $this->headers($settings) + ['Authorization' => 'Basic ' . base64_encode($client . ':' . $secret)];
            $form = ['grant_type' => 'client_credentials'];
            if ($refresh !== null) {
                $headers['WM_PARTNER.ID'] = $settings['account'];
                $form = ['grant_type' => 'refresh_token', 'refresh_token' => $refresh];
            }
            $result = $this->http->json('POST', self::API . '/token', null, ['headers' => $headers, 'form_params' => $form]);
            $this->checkErrors($result);
            $token = $result['access_token'] ?? null;
        }
        if (!is_string($token) || !preg_match('/^[\x21-\x7e]{1,8192}$/D', $token)) {
            throw new Failure('invalid_walmart_token', false, true);
        }
        if (isset($key, $result['expires_in']) && is_int($result['expires_in']) && $result['expires_in'] > 60) {
            $this->tokens[$key] = ['value' => $token, 'expires' => time() + min(900, $result['expires_in']) - 60];
        }
        return $token;
    }
}
