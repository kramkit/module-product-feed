<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;

class Ebay implements Adapter
{
    private const MARKETS = [
        'EBAY_US' => 'USD', 'EBAY_GB' => 'GBP', 'EBAY_CA' => 'CAD', 'EBAY_AU' => 'AUD',
        'EBAY_DE' => 'EUR', 'EBAY_FR' => 'EUR', 'EBAY_IT' => 'EUR', 'EBAY_ES' => 'EUR',
        'EBAY_NL' => 'EUR', 'EBAY_AT' => 'EUR', 'EBAY_IE' => 'EUR', 'EBAY_PL' => 'PLN',
    ];
    private const ROOT = '/sell/inventory/v1/';

    public function __construct(private readonly Http $http)
    {
    }

    public function identity(array $settings): array
    {
        $market = $settings['marketplace'] ?? '';
        $environment = $settings['environment'] ?? '';
        if (!is_string($market) || !isset(self::MARKETS[$market]) || !in_array($environment, ['sandbox', 'production'], true)) {
            throw new Failure('invalid_ebay_market', false, true);
        }
        $keys = isset($settings['token_env']) ? ['token_env'] : ['client_id_env', 'client_secret_env', 'refresh_token_env'];
        foreach ($keys as $key) {
            if (!is_string($settings[$key] ?? null) || !preg_match('/^[A-Z_][A-Z0-9_]{0,79}$/D', $settings[$key])) {
                throw new Failure('invalid_ebay_authentication', false, true);
            }
        }
        return ['account' => $settings['account'], 'environment' => $environment, 'marketplace' => $market];
    }

    public function plan(array $settings, array $row): array
    {
        $target = $this->identity($settings);
        $offer = Offer::values($row, $this->currency($target['marketplace']));
        $id = $row['marketplace_id'] ?? '';
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,39}$/D', $id) || mb_strlen($offer['sku']) > 50) {
            throw new Failure('invalid_ebay_offer');
        }
        return $target + $offer + ['offer_id' => $id];
    }

    public function apply(array $settings, array $plan): ?string
    {
        $token = $this->token($settings);
        $current = $this->read($settings, $plan, $token);
        if ($current['matched']) {
            return null;
        }
        $response = $this->http->json('POST', $this->host($settings) . self::ROOT . 'bulk_update_price_quantity', $token, [
            'json' => ['requests' => [[
                'sku' => $plan['sku'],
                'offers' => [[
                    'offerId' => $plan['offer_id'], 'availableQuantity' => $plan['quantity'],
                    'price' => ['value' => $plan['amount'], 'currency' => self::MARKETS[$plan['marketplace']]],
                ]],
            ]]],
        ]);
        $rows = $response['responses'] ?? null;
        $result = $rows[0] ?? [];
        if (!is_array($rows) || count($rows) !== 1 || ($result['sku'] ?? null) !== $plan['sku']
            || ($result['offerId'] ?? null) !== $plan['offer_id']
        ) {
            throw new Failure('ebay_response_mismatch');
        }
        $status = $result['statusCode'] ?? 0;
        if ($status !== 200 || !empty($result['errors'])) {
            throw new Failure('ebay_update_rejected', $status === 429 || $status >= 500);
        }
        return null;
    }

    public function observe(array $settings, array $plan, ?string $operation = null): array
    {
        return $this->read($settings, $plan, $this->token($settings));
    }

    private function read(array $settings, array $plan, string $token): array
    {
        $rebuilt = $this->plan($settings, [
            'id' => $plan['sku'], 'marketplace_id' => $plan['offer_id'],
            'price' => $plan['price'], 'quantity' => $plan['quantity'],
        ]);
        if ($plan !== $rebuilt) {
            throw new Failure('ebay_binding_mismatch', false, true);
        }
        $url = $this->host($settings) . self::ROOT;
        $offer = $this->http->json('GET', $url . 'offer/' . $plan['offer_id'], $token);
        if (($offer['sku'] ?? null) !== $plan['sku'] || ($offer['offerId'] ?? null) !== $plan['offer_id']
            || ($offer['marketplaceId'] ?? null) !== $plan['marketplace']
            || ($offer['status'] ?? null) !== 'PUBLISHED' || ($offer['format'] ?? null) !== 'FIXED_PRICE'
        ) {
            throw new Failure('ebay_offer_mismatch');
        }
        $amount = $offer['pricingSummary']['price'] ?? [];
        $price = Offer::money($amount['value'] ?? null, $amount['currency'] ?? null);
        $quantity = Offer::quantity($offer['availableQuantity'] ?? null);
        if ($price === null || $quantity === null || $amount['currency'] !== self::MARKETS[$plan['marketplace']]) {
            throw new Failure('invalid_ebay_offer_response');
        }
        // Changing shared SKU inventory can change unrelated listings. Only update the offer allocation.
        $inventory = $this->http->json('GET', $url . 'inventory_item/' . rawurlencode($plan['sku']), $token);
        $capacity = Offer::quantity($inventory['availability']['shipToLocationAvailability']['quantity'] ?? null);
        if (($inventory['sku'] ?? null) !== $plan['sku'] || $capacity === null || $plan['quantity'] > $capacity) {
            throw new Failure('ebay_inventory_capacity');
        }
        return ['matched' => $price === $plan['price'] && $quantity === $plan['quantity'], 'price' => $price, 'quantity' => $quantity];
    }

    public function currency(string $marketplace): string
    {
        return self::MARKETS[$marketplace] ?? throw new Failure('invalid_ebay_market', false, true);
    }

    public function host(array $settings): string
    {
        $this->identity($settings);
        return $settings['environment'] === 'sandbox' ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com';
    }

    public function token(array $settings, bool $listing = false): string
    {
        $this->identity($settings);
        if (isset($settings['token_env'])) {
            return Connection::secret($settings, 'token_env');
        }
        $result = $this->http->json('POST', $this->host($settings) . '/identity/v1/oauth2/token', null, [
            'auth' => [Connection::secret($settings, 'client_id_env'), Connection::secret($settings, 'client_secret_env')],
            'form_params' => [
                'grant_type' => 'refresh_token', 'refresh_token' => Connection::secret($settings, 'refresh_token_env'),
                'scope' => 'https://api.ebay.com/oauth/api_scope/sell.inventory' . ($listing
                    ? ' https://api.ebay.com/oauth/api_scope/sell.account.readonly'
                    : ''),
            ],
        ]);
        if (!is_string($result['access_token'] ?? null) || $result['access_token'] === '') {
            throw new Failure('ebay_oauth_failed', false, true);
        }
        return $result['access_token'];
    }
}
