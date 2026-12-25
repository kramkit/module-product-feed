<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;

final class EbayApi
{
    private const ROOT = '/sell/inventory/v1/';

    public function __construct(
        private readonly Http $http,
        public readonly string $host,
        public readonly string $token
    ) {
    }

    public function inventory(string $sku): ?array
    {
        return $this->read('inventory_item/' . rawurlencode($sku), [25702, 25710]);
    }

    public function offers(string $sku): array
    {
        $result = $this->read('offer', [25702, 25710, 25713], ['sku' => $sku, 'limit' => 2]);
        if ($result === null || ($result['total'] ?? null) === 0 && empty($result['offers']) && empty($result['next'])) {
            return ['offers' => [], 'more' => false];
        }
        $offers = $result['offers'] ?? null;
        if (!is_array($offers) || !array_is_list($offers)) {
            throw new Failure('invalid_ebay_offer_search_response', true, true);
        }
        foreach ($offers as $offer) {
            if (($offer['sku'] ?? null) !== $sku || !self::isId($offer['offerId'] ?? null)) {
                throw new Failure('invalid_ebay_offer_search_response', true, true);
            }
        }
        return ['offers' => $offers, 'more' => !empty($result['next']) || ($result['total'] ?? 0) > count($offers)];
    }

    public function offer(string $offerId): ?array
    {
        return $this->read('offer/' . $offerId, [25710, 25713]);
    }

    public function write(
        string $method,
        string $resource,
        string $language,
        array $expected,
        ?array $payload = null
    ): array {
        $options = ['headers' => ['Accept' => 'application/json', 'Content-Language' => $language]];
        if ($payload !== null) {
            $options['json'] = $payload;
        }
        $response = $this->http->request($method, $this->host . self::ROOT . $resource, $this->token, $options, [400, 404, 409, 422]);
        $status = $response->getStatusCode();
        $data = $status === 204 ? [] : $this->decode((string)$response->getBody());
        $error = $this->errorId($data);
        if (in_array($status, [400, 404, 422], true) && $error !== null) {
            return ['error_id' => $error];
        }
        if (!in_array($status, $expected, true) || !empty($data['errors'])) {
            throw new Failure('unconfirmed_ebay_mutation', true, false, 0, $status);
        }
        return ['data' => $data];
    }

    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,39}$/D', $value) === 1;
    }

    private function read(string $resource, array $absenceCodes, array $query = []): ?array
    {
        $response = $this->http->request('GET', $this->host . self::ROOT . $resource, $this->token, [
            'headers' => ['Accept' => 'application/json'], 'query' => $query,
        ], [400, 404]);
        $status = $response->getStatusCode();
        $data = $this->decode((string)$response->getBody());
        if (in_array($status, [400, 404], true) && in_array($this->errorId($data), $absenceCodes, true)
            && count($data['errors']) === 1
        ) {
            return null;
        }
        if ($status !== 200 || !empty($data['errors'])) {
            throw new Failure('ebay_inventory_read_failed', false, false, 0, $status);
        }
        return $data;
    }

    private function decode(string $body): array
    {
        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Failure('invalid_ebay_listing_response', true, true);
        }
        if (!is_array($data)) {
            throw new Failure('invalid_ebay_listing_response', true, true);
        }
        return $data;
    }

    private function errorId(array $data): ?int
    {
        $error = $data['errors'][0] ?? null;
        return ($error['domain'] ?? null) === 'API_INVENTORY' && is_int($error['errorId'] ?? null)
            && $error['errorId'] > 0 && $error['errorId'] < 100000 ? $error['errorId'] : null;
    }
}
