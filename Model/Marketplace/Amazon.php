<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;

class Amazon implements Adapter
{
    private const HOST = 'https://sellingpartnerapi-na.amazon.com';
    private const LISTINGS = '/listings/2021-08-01/items/';
    private const MARKETPLACE = 'ATVPDKIKX0DER';
    private const CURRENCY = 'USD';
    private const AUDIENCE = 'ALL';
    private const FULFILLMENT = 'DEFAULT';
    private const REFRESH_KEYS = ['client_id_env', 'client_secret_env', 'refresh_token_env'];

    private array $tokens = [];

    public function __construct(private readonly Http $http)
    {
    }

    public function identity(array $settings): array
    {
        $seller = $settings['account'] ?? null;
        if (!is_string($seller) || !preg_match('/^[A-Z0-9]{5,32}$/D', $seller)
            || ($settings['marketplace_id'] ?? self::MARKETPLACE) !== self::MARKETPLACE
            || ($settings['currency'] ?? self::CURRENCY) !== self::CURRENCY
            || ($settings['fulfillment_channel'] ?? self::FULFILLMENT) !== self::FULFILLMENT
        ) {
            throw new Failure('invalid_amazon_destination', false, true);
        }
        $keys = array_key_exists('token_env', $settings) ? ['token_env'] : self::REFRESH_KEYS;
        foreach ($keys as $key) {
            if (!is_string($settings[$key] ?? null) || !preg_match('/^[A-Z_][A-Z0-9_]{0,79}$/D', $settings[$key])) {
                throw new Failure('invalid_amazon_credential_settings', false, true);
            }
        }
        if ($keys === ['token_env'] && array_intersect_key($settings, array_flip(self::REFRESH_KEYS))) {
            throw new Failure('invalid_amazon_credential_settings', false, true);
        }
        return [
            'account' => $seller,
            'marketplace_id' => self::MARKETPLACE,
            'currency' => self::CURRENCY,
            'fulfillment_channel' => self::FULFILLMENT,
        ];
    }

    public function plan(array $settings, array $row): array
    {
        $destination = $this->identity($settings);
        $offer = Offer::values($row, self::CURRENCY);
        if (!in_array($row['warehouse_id'] ?? '', ['', self::FULFILLMENT], true)) {
            throw new Failure('invalid_amazon_fulfillment_channel');
        }
        return $offer + $destination + ['payload' => [
            'productType' => 'PRODUCT',
            'patches' => [
                [
                    'op' => 'merge',
                    'path' => '/attributes/purchasable_offer',
                    'value' => [[
                        'marketplace_id' => self::MARKETPLACE,
                        'currency' => self::CURRENCY,
                        'audience' => self::AUDIENCE,
                        'our_price' => [['schedule' => [['value_with_tax' => (float)$offer['amount']]]]],
                    ]],
                ],
                [
                    'op' => 'merge',
                    'path' => '/attributes/fulfillment_availability',
                    'value' => [['fulfillment_channel_code' => self::FULFILLMENT, 'quantity' => $offer['quantity']]],
                ],
            ],
        ]];
    }

    public function apply(array $settings, array $plan): ?string
    {
        $plan = $this->checkedPlan($settings, $plan);
        $token = $this->token($settings);
        [$price, $quantity] = $this->snapshot($plan, $token, false);
        if ($price === null || !str_ends_with($price, ' ' . self::CURRENCY) || $quantity === null) {
            throw new Failure('amazon_existing_offer_required');
        }
        $result = $this->listing('PATCH', $plan, $token, ['includedData' => 'issues']);
        $status = $result['status'] ?? null;
        if (($result['sku'] ?? null) !== $plan['sku'] || !in_array($status, ['ACCEPTED', 'INVALID'], true)) {
            throw new Failure('invalid_amazon_submission_response', true);
        }
        $this->checkIssues($result);
        if ($status === 'INVALID') {
            throw new Failure('amazon_offer_rejected');
        }
        if (!is_string($result['submissionId'] ?? null) || $result['submissionId'] === '') {
            throw new Failure('invalid_amazon_submission_response', true);
        }
        return null;
    }

    public function observe(array $settings, array $plan, ?string $operation = null): array
    {
        $plan = $this->checkedPlan($settings, $plan);
        [$price, $quantity] = $this->snapshot($plan, $this->token($settings), true);
        return [
            'matched' => $price === $plan['price'] && $quantity === $plan['quantity'],
            'price' => $price,
            'quantity' => $quantity,
        ];
    }

    public function api(array $settings, string $method, string $path, array $options = []): array
    {
        $this->identity($settings);
        return $this->authorizedJson($method, $path, $this->token($settings), $options);
    }

    private function checkedPlan(array $settings, array $plan): array
    {
        $expected = $this->plan($settings, [
            'id' => $plan['sku'] ?? null,
            'price' => $plan['price'] ?? null,
            'quantity' => $plan['quantity'] ?? null,
        ]);
        foreach (['account', 'marketplace_id', 'currency', 'fulfillment_channel', 'sku', 'price', 'quantity'] as $key) {
            if (($plan[$key] ?? null) !== $expected[$key]) {
                throw new Failure('invalid_amazon_offer_plan');
            }
        }
        return $expected;
    }

    private function snapshot(array $plan, string $token, bool $checkIssues): array
    {
        $result = $this->listing('GET', $plan, $token, [
            'includedData' => $checkIssues ? 'offers,fulfillmentAvailability,issues' : 'offers,fulfillmentAvailability,attributes',
        ]);
        if (($result['sku'] ?? null) !== $plan['sku']) {
            throw new Failure('invalid_amazon_listing_response', true);
        }
        if ($checkIssues) {
            $this->checkIssues($result);
        }
        return $this->liveValues($result, !$checkIssues);
    }

    /** Use the live datasets, as submitted attributes may precede marketplace processing. */
    public function liveValues(array $result, bool $allowSubmittedPrice = false): array
    {
        $offers = $this->entries($result, 'offers');
        $retail = array_values(array_filter($offers, static function (array $offer): bool {
            return ($offer['marketplaceId'] ?? null) === self::MARKETPLACE
                && ($offer['offerType'] ?? null) === 'B2C'
                && (!array_key_exists('audience', $offer) || ($offer['audience']['value'] ?? null) === self::AUDIENCE);
        }));
        $channels = $this->entries($result, 'fulfillmentAvailability');
        $default = array_values(array_filter($channels, static function (array $channel): bool {
            return ($channel['fulfillmentChannelCode'] ?? null) === self::FULFILLMENT;
        }));
        $amount = count($retail) === 1 ? ($retail[0]['price'] ?? null) : null;
        $price = $allowSubmittedPrice && !$retail
            ? $this->submittedPrice($result['attributes']['purchasable_offer'] ?? [])
            : Offer::money($amount['amount'] ?? null, $amount['currencyCode'] ?? null);
        return [$price, count($default) === 1 ? Offer::quantity($default[0]['quantity'] ?? null) : null];
    }

    private function submittedPrice(mixed $offers): ?string
    {
        $entries = $this->entries(['offers' => $offers], 'offers');
        $matches = array_values(array_filter($entries, static function (array $offer): bool {
            return ($offer['marketplace_id'] ?? null) === self::MARKETPLACE
                && ($offer['currency'] ?? null) === self::CURRENCY
                && ($offer['audience'] ?? self::AUDIENCE) === self::AUDIENCE;
        }));
        return count($matches) === 1
            ? Offer::money($matches[0]['our_price'][0]['schedule'][0]['value_with_tax'] ?? null, self::CURRENCY)
            : null;
    }

    private function listing(string $method, array $plan, string $token, array $query): array
    {
        $options = [
            'query' => ['marketplaceIds' => self::MARKETPLACE, 'issueLocale' => 'en_US'] + $query,
        ];
        if ($method === 'PATCH') {
            $options['json'] = $plan['payload'];
        }
        return $this->authorizedJson($method, self::LISTINGS . $plan['account'] . '/' . rawurlencode($plan['sku']), $token, $options);
    }

    private function authorizedJson(string $method, string $path, string $token, array $options): array
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new Failure('invalid_amazon_request_path', false, true);
        }
        $options['headers'] = [
            'x-amz-access-token' => $token,
            'x-amz-date' => gmdate('Ymd\THis\Z'),
            'User-Agent' => 'KramKitProductFeed/1.0 (Language=PHP/' . PHP_VERSION . ')',
        ];
        $result = $this->http->json($method, self::HOST . $path, null, $options);
        if (!empty($result['errors'])) {
            throw new Failure('amazon_listing_request_rejected');
        }
        return $result;
    }

    private function checkIssues(array $result): void
    {
        foreach ($this->entries($result, 'issues') as $issue) {
            if (($issue['severity'] ?? null) === 'ERROR') {
                throw new Failure('amazon_listing_issue');
            }
            if (!in_array($issue['severity'] ?? null, ['WARNING', 'INFO'], true)) {
                throw new Failure('invalid_amazon_listing_response', true);
            }
        }
    }

    private function entries(array $result, string $field): array
    {
        $entries = $result[$field] ?? [];
        if (!is_array($entries) || !array_is_list($entries) || array_filter($entries, 'is_array') !== $entries) {
            throw new Failure('invalid_amazon_listing_response', true);
        }
        return $entries;
    }

    private function token(array $settings): string
    {
        if (isset($settings['token_env'])) {
            $token = Connection::secret($settings, 'token_env');
        } else {
            $client = Connection::secret($settings, 'client_id_env');
            $secret = Connection::secret($settings, 'client_secret_env');
            $refresh = Connection::secret($settings, 'refresh_token_env');
            $key = hash('sha256', implode("\0", [$settings['account'], $client, $secret, $refresh]));
            if (($this->tokens[$key]['expires'] ?? 0) > time()) {
                return $this->tokens[$key]['value'];
            }
            $result = $this->http->json('POST', 'https://api.amazon.com/auth/o2/token', null, ['form_params' => [
                'grant_type' => 'refresh_token',
                'client_id' => $client,
                'client_secret' => $secret,
                'refresh_token' => $refresh,
            ]]);
            $token = $result['access_token'] ?? null;
        }
        if (!is_string($token) || !preg_match('/^[\x21-\x7e]{1,2048}$/D', $token)) {
            throw new Failure('invalid_amazon_token', false, true);
        }
        if (isset($key, $result['expires_in']) && is_int($result['expires_in']) && $result['expires_in'] > 60) {
            $this->tokens[$key] = ['value' => $token, 'expires' => time() + min(3600, $result['expires_in']) - 60];
        }
        return $token;
    }
}
