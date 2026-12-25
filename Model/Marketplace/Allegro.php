<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use Psr\Http\Message\ResponseInterface;

class Allegro implements Adapter
{
    private const BASE_URLS = [
        'production' => 'https://api.allegro.pl',
        'sandbox' => 'https://api.allegro.pl.allegrosandbox.pl',
    ];
    private const CURRENCIES = [
        'allegro-pl' => 'PLN',
        'allegro-cz' => 'CZK',
        'allegro-sk' => 'EUR',
        'allegro-hu' => 'HUF',
    ];
    private const MEDIA_TYPE = 'application/vnd.allegro.public.v1+json';
    private const OPERATION_ID = '[a-fA-F0-9]{8}(?:-[a-fA-F0-9]{4}){3}-[a-fA-F0-9]{12}';

    public function __construct(private readonly Http $http)
    {
    }

    /** Authenticate a configured seller on a fixed Allegro origin. */
    public function authenticate(array $settings, bool $requireBaseMarket = false): array
    {
        $destination = $this->identity($settings);
        $baseUrl = self::BASE_URLS[$destination['environment']];
        $token = $this->accountToken($settings, $destination, $baseUrl, $requireBaseMarket);
        return [$baseUrl, $token, $destination];
    }

    public function identity(array $settings): array
    {
        $environment = $settings['environment'] ?? null;
        $marketplace = $settings['marketplace'] ?? null;
        $account = $settings['account'] ?? null;
        $token = $settings['token_env'] ?? null;
        if (!is_string($environment) || !isset(self::BASE_URLS[$environment])
            || !is_string($marketplace) || !isset(self::CURRENCIES[$marketplace])
            || (!is_int($account) && !is_string($account)) || !preg_match('/^[1-9][0-9]{0,24}$/D', (string)$account)
            || !is_string($token) || !preg_match('/^[A-Z_][A-Z0-9_]{0,79}$/D', $token)
        ) {
            throw new Failure('invalid_marketplace_configuration', false, true);
        }
        $currency = self::CURRENCIES[$marketplace];
        if (array_key_exists('currency', $settings) && $settings['currency'] !== $currency) {
            throw new Failure('invalid_marketplace_configuration', false, true);
        }
        return ['environment' => $environment, 'account' => (string)$account, 'marketplace' => $marketplace,
            'currency' => $currency];
    }

    public function plan(array $settings, array $row): array
    {
        $currency = $this->identity($settings)['currency'];
        $values = Offer::values($row, $currency);
        if (mb_strlen($values['sku']) > 100 || $values['quantity'] > 999999) {
            throw new Failure('invalid_allegro_offer');
        }
        $amount = $values['amount'];
        if ($currency === 'HUF') {
            if (!preg_match('/[05]\.00$/D', $amount)) {
                throw new Failure('invalid_allegro_price_precision');
            }
            $amount = substr($amount, 0, -3);
        }
        return $values + [
            'marketplace_id' => $this->offerId($row['marketplace_id'] ?? null),
            'payload' => [
                'sellingMode' => ['price' => ['amount' => $amount, 'currency' => $currency]],
                'stock' => ['available' => $values['quantity'], 'unit' => 'UNIT'],
            ],
        ];
    }

    public function apply(array $settings, array $plan): ?string
    {
        $destination = $this->identity($settings);
        $baseUrl = self::BASE_URLS[$destination['environment']];
        $url = $baseUrl . $this->offerPath($plan);
        $token = $this->accountToken($settings, $destination, $baseUrl);
        if ($this->read($destination, $plan, $url, $token)['matched']) {
            return null;
        }
        try {
            $response = $this->request('PATCH', $url, $token, ['json' => $plan['payload']]);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 409) {
                throw new Failure('allegro_offer_busy', true, false, $failure->retryAfter, 409);
            }
            throw $failure;
        }
        if ($response->getStatusCode() === 200) {
            return null;
        }
        if ($response->getStatusCode() !== 202) {
            throw new Failure('invalid_marketplace_response', false, true);
        }

        // Preserve only the operation ID and constrain the Location to the expected offer.
        $location = $response->getHeaderLine('Location');
        $operationId = basename($location);
        $operationPath = $this->offerPath($plan) . '/operations/' . $operationId;
        if (!preg_match('/^' . self::OPERATION_ID . '$/D', $operationId)
            || !$this->matchesLocation($location, $baseUrl, $operationPath)
        ) {
            throw new Failure('invalid_allegro_operation_location', false, true);
        }
        return $operationId;
    }

    public function observe(array $settings, array $plan, ?string $operation = null): array
    {
        $destination = $this->identity($settings);
        $baseUrl = self::BASE_URLS[$destination['environment']];
        $path = $this->offerPath($plan);
        $url = $baseUrl . $path;
        if ($operation !== null && !preg_match('/^' . self::OPERATION_ID . '$/D', $operation)) {
            throw new Failure('invalid_allegro_operation_id', false, true);
        }
        $token = $this->accountToken($settings, $destination, $baseUrl);
        if ($operation !== null) {
            $response = $this->request('GET', $url . '/operations/' . $operation, $token, [], [303]);
            if ($response->getStatusCode() === 202) {
                $after = $response->getHeaderLine('Retry-After');
                $retryAfter = ctype_digit($after) ? min(86400, (int)$after) : 0;
                throw new Failure('operation_pending', true, false, $retryAfter, 202);
            }
            if ($response->getStatusCode() !== 303
                || !$this->matchesLocation($response->getHeaderLine('Location'), $baseUrl, $path)
            ) {
                throw new Failure('invalid_allegro_operation_location', false, true);
            }
        }
        return $this->read($destination, $plan, $url, $token);
    }

    private function offerId(mixed $id): string
    {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,24}$/D', (string)$id)) {
            throw new Failure('invalid_marketplace_id');
        }
        return (string)$id;
    }

    private function offerPath(array $plan): string
    {
        return '/sale/product-offers/' . $this->offerId($plan['marketplace_id'] ?? null);
    }

    private function accountToken(
        array $settings,
        array $destination,
        string $baseUrl,
        bool $requireBaseMarket = false
    ): string {
        $token = Connection::secret($settings, 'token_env');
        $account = $this->get($baseUrl . '/me', $token);
        if (($account['id'] ?? null) !== $destination['account']) {
            throw new Failure('marketplace_account_mismatch', false, true);
        }
        if ($requireBaseMarket && ($account['baseMarketplace']['id'] ?? null) !== $destination['marketplace']) {
            throw new Failure('marketplace_offer_location_mismatch', false, true);
        }
        return $token;
    }

    private function read(array $destination, array $plan, string $url, string $token): array
    {
        $offer = $this->get($url, $token);
        $price = $offer['sellingMode']['price'] ?? null;
        if (($offer['id'] ?? null) !== $plan['marketplace_id']
            || ($offer['external']['id'] ?? null) !== $plan['sku']
            || ($offer['publication']['marketplaces']['base']['id'] ?? null) !== $destination['marketplace']
            || ($offer['sellingMode']['format'] ?? null) !== 'BUY_NOW'
            || ($offer['stock']['unit'] ?? null) !== 'UNIT'
            || ($price['currency'] ?? null) !== $destination['currency']
        ) {
            throw new Failure('marketplace_offer_mismatch');
        }
        $observedPrice = Offer::money($price['amount'] ?? null, $destination['currency']);
        $quantity = Offer::quantity($offer['stock']['available'] ?? null);
        if ($observedPrice === null || $quantity === null) {
            throw new Failure('invalid_marketplace_response', true);
        }
        return ['matched' => $observedPrice === $plan['price'] && $quantity === $plan['quantity'],
            'price' => $observedPrice, 'quantity' => $quantity];
    }

    public function get(string $url, string $token): array
    {
        $response = $this->request('GET', $url, $token);
        try {
            $data = json_decode((string)$response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Failure('invalid_marketplace_response', true);
        }
        if ($response->getStatusCode() !== 200 || !is_array($data) || array_is_list($data)
            || isset($data['errors']) || isset($data['error'])
        ) {
            throw new Failure('invalid_marketplace_response', true);
        }
        return $data;
    }

    public function request(
        string $method,
        string $url,
        string $token,
        array $options = [],
        array $acceptedStatuses = []
    ): ResponseInterface {
        $origin = parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);
        if (!in_array($origin, self::BASE_URLS, true) || !str_starts_with($url, $origin . '/')) {
            throw new Failure('invalid_marketplace_origin', false, true);
        }
        $options['headers'] = ['Accept' => self::MEDIA_TYPE, 'Accept-Language' => 'en-US'];
        if (isset($options['json'])) {
            $options['headers']['Content-Type'] = self::MEDIA_TYPE;
        }
        return $this->http->request($method, $url, $token, $options, $acceptedStatuses);
    }

    private function matchesLocation(string $location, string $baseUrl, string $path): bool
    {
        return $location === $baseUrl . $path || $location === $path;
    }
}
