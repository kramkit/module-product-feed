<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use Psr\Http\Message\ResponseInterface;

class Kaufland implements Adapter
{
    private const BASE_URLS = [
        'production' => 'https://sellerapi.kaufland.com/v2',
        'playground' => 'https://sellerapi-playground.kaufland.com/v2',
    ];
    private const CURRENCIES = [
        'de' => 'EUR',
        'cz' => 'CZK',
        'sk' => 'EUR',
        'pl' => 'PLN',
        'at' => 'EUR',
        'fr' => 'EUR',
        'it' => 'EUR',
        'es' => 'EUR',
        'nl' => 'EUR',
    ];
    private const MAX_LISTING_PRICE = 2147483647;

    public function __construct(private readonly Http $http)
    {
    }

    public function baseUrl(array $settings): string
    {
        return self::BASE_URLS[$this->identity($settings)['environment']];
    }

    public function identity(array $settings): array
    {
        $environment = $settings['environment'] ?? null;
        $storefront = $settings['storefront'] ?? null;
        if (!is_string($environment) || !isset(self::BASE_URLS[$environment])
            || !is_string($storefront) || !isset(self::CURRENCIES[$storefront])
        ) {
            throw new Failure('invalid_marketplace_configuration', false, true);
        }
        $credentialFields = ['client_key_env', 'secret_key_env'];
        if (array_key_exists('partner_client_key_env', $settings) || array_key_exists('partner_secret_key_env', $settings)) {
            $credentialFields[] = 'partner_client_key_env';
            $credentialFields[] = 'partner_secret_key_env';
        }
        foreach ($credentialFields as $field) {
            $name = $settings[$field] ?? null;
            if (!is_string($name) || !preg_match('/^[A-Z_][A-Z0-9_]{0,79}$/D', $name)) {
                throw new Failure('invalid_marketplace_configuration', false, true);
            }
        }
        $currency = self::CURRENCIES[$storefront];
        if (array_key_exists('currency', $settings) && $settings['currency'] !== $currency) {
            throw new Failure('invalid_marketplace_configuration', false, true);
        }
        return ['environment' => $environment, 'storefront' => $storefront, 'currency' => $currency];
    }

    public function plan(array $settings, array $row): array
    {
        $values = Offer::values($row, $this->identity($settings)['currency']);
        $price = (int)str_replace('.', '', $values['amount']);
        if ($price < 1 || $price > self::MAX_LISTING_PRICE) {
            throw new Failure('invalid_kaufland_listing_price');
        }
        return $values + [
            'marketplace_id' => $this->unitId($row['marketplace_id'] ?? null),
            'payload' => ['listing_price' => $price, 'amount' => $values['quantity']],
        ];
    }

    public function apply(array $settings, array $plan): ?string
    {
        $destination = $this->identity($settings);
        $url = $this->unitUrl($destination, $plan);
        if ($this->read($settings, $destination, $plan, $url)['matched']) {
            return null;
        }
        $body = json_encode($plan['payload'], JSON_THROW_ON_ERROR);
        $response = $this->request($settings, 'PATCH', $url, $body);
        if ($response->getStatusCode() !== 200) {
            throw new Failure('invalid_marketplace_response', false, true);
        }
        return null;
    }

    public function observe(array $settings, array $plan, ?string $operation = null): array
    {
        $destination = $this->identity($settings);
        if ($operation !== null) {
            throw new Failure('invalid_kaufland_operation_id', false, true);
        }
        return $this->read($settings, $destination, $plan, $this->unitUrl($destination, $plan));
    }

    private function unitId(mixed $id): string
    {
        $maxId = '9223372036854775807';
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string)$id)
            || (strlen((string)$id) === strlen($maxId) && strcmp((string)$id, $maxId) > 0)
        ) {
            throw new Failure('invalid_marketplace_id');
        }
        return (string)$id;
    }

    private function unitUrl(array $destination, array $plan): string
    {
        return self::BASE_URLS[$destination['environment']] . '/units/' . $this->unitId($plan['marketplace_id'] ?? null)
            . '?storefront=' . $destination['storefront'];
    }

    private function read(array $settings, array $destination, array $plan, string $url): array
    {
        $response = $this->request($settings, 'GET', $url);
        try {
            $data = json_decode((string)$response->getBody(), true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new Failure('invalid_marketplace_response', true);
        }
        $unit = $data['data'] ?? null;
        if ($response->getStatusCode() !== 200 || !is_array($unit)) {
            throw new Failure('invalid_marketplace_response', true);
        }
        $id = $unit['id_unit'] ?? null;
        $storefront = $unit['storefront'] ?? null;
        if ((!is_int($id) && !is_string($id)) || (string)$id !== $plan['marketplace_id']
            || ($unit['id_offer'] ?? null) !== $plan['sku']
            || !is_string($storefront) || strtolower($storefront) !== $destination['storefront']
            || ($unit['currency'] ?? null) !== $destination['currency']
            || ($unit['fulfillment_type'] ?? null) !== 'fulfilled_by_merchant'
        ) {
            throw new Failure('marketplace_offer_mismatch');
        }
        $listingPrice = $unit['listing_price'] ?? null;
        $price = $unit['price'] ?? null;
        $quantity = Offer::quantity($unit['amount'] ?? null);
        if (!is_int($listingPrice) || $listingPrice < 1 || $listingPrice > self::MAX_LISTING_PRICE
            || !is_int($price) || $price < 1 || $price > self::MAX_LISTING_PRICE || $quantity === null
        ) {
            throw new Failure('invalid_marketplace_response', true);
        }
        $observedPrice = sprintf('%d.%02d %s', intdiv($price, 100), $price % 100, $destination['currency']);
        return ['matched' => $observedPrice === $plan['price'] && $listingPrice === $plan['payload']['listing_price']
            && $quantity === $plan['quantity'], 'price' => $observedPrice, 'quantity' => $quantity];
    }

    public function request(array $settings, string $method, string $url, string $body = ''): ResponseInterface
    {
        if (!str_starts_with($url, $this->baseUrl($settings) . '/')) {
            throw new Failure('invalid_marketplace_origin', false, true);
        }
        $timestamp = (string)time();
        $signatureInput = implode("\n", [$method, $url, $body, $timestamp]);
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'KramKit Product Feed',
            'Shop-Client-Key' => $this->clientKey($settings, 'client_key_env'),
            'Shop-Timestamp' => $timestamp,
            'Shop-Signature' => hash_hmac('sha256', $signatureInput, Connection::secret($settings, 'secret_key_env')),
        ];
        if (isset($settings['partner_client_key_env'])) {
            $headers['Shop-Partner-Client-Key'] = $this->clientKey($settings, 'partner_client_key_env');
            $headers['Shop-Partner-Signature'] = hash_hmac(
                'sha256',
                $signatureInput,
                Connection::secret($settings, 'partner_secret_key_env')
            );
        }
        $options = ['headers' => $headers];
        if ($body !== '') {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = $body;
        }
        return $this->http->request($method, $url, null, $options);
    }

    private function clientKey(array $settings, string $field): string
    {
        $key = Connection::secret($settings, $field);
        if (preg_match('/[^\x21-\x7e]/', $key)) {
            throw new Failure('invalid_credential', false, true);
        }
        return $key;
    }
}
