<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Marketplace\Kaufland as Marketplace;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Remote\Failure;
use Psr\Http\Message\ResponseInterface;

class Kaufland implements Provider
{
    private const LOCALES = [
        'de' => 'de-DE', 'cz' => 'cs-CZ', 'sk' => 'sk-SK', 'pl' => 'pl-PL', 'at' => 'de-AT',
        'fr' => 'fr-FR', 'it' => 'it-IT', 'es' => 'es-ES', 'nl' => 'nl-NL',
    ];
    private const MAX_ID = '9223372036854775807';
    private const MAX_PRICE = 2147483647;
    private const GRADES = ['AS_NEW', 'VERY_GOOD', 'GOOD', 'ACCEPTABLE'];

    public function __construct(private readonly Marketplace $api)
    {
    }

    public function plan(array $settings, array $row): array
    {
        $identity = $this->api->identity($settings);
        $merchant = $settings['listing'] ?? [];
        $values = Offer::values($row, $identity['currency']);
        $storefront = $identity['storefront'];
        $locale = self::LOCALES[$storefront];
        if (isset($merchant['locale']) && $merchant['locale'] !== $locale) {
            throw new Failure('invalid_kaufland_listing_locale');
        }
        if (isset($row['language']) && !in_array($row['language'], [$locale, substr($locale, 0, 2)], true)) {
            throw new Failure('invalid_kaufland_listing_language');
        }
        if ($values['quantity'] < 1 || $values['quantity'] > 99999 || ($row['availability'] ?? null) !== 'in_stock') {
            throw new Failure('invalid_kaufland_listing_stock');
        }
        $minor = (int)str_replace('.', '', $values['amount']);
        if ($minor < 1 || $minor > self::MAX_PRICE) {
            throw new Failure('invalid_kaufland_listing_price');
        }
        $ean = $this->ean($row['gtin'] ?? null);
        $title = $this->text($row['title'] ?? null, 250, 'invalid_kaufland_listing_title');
        $description = $this->text($row['description'] ?? null, 5000, 'invalid_kaufland_listing_description');
        $images = $this->images($row);
        $shippingGroup = $this->id($merchant['shipping_group_id'] ?? null, 'invalid_kaufland_shipping_group');
        $handling = Offer::quantity($merchant['handling_time'] ?? $row['lead_time'] ?? null);
        if ($handling === null || $handling > 100) {
            throw new Failure('invalid_kaufland_handling_time');
        }
        $payload = [
            'id_offer' => $values['sku'], 'ean' => $ean, 'listing_price' => $minor,
            'amount' => $values['quantity'], 'condition' => $this->condition($row, $merchant),
            'id_shipping_group' => (int)$shippingGroup, 'handling_time' => $handling,
        ];
        if (isset($merchant['warehouse_id']) || isset($row['warehouse_id'])) {
            $payload['id_warehouse'] = (int)$this->id($merchant['warehouse_id'] ?? $row['warehouse_id'], 'invalid_kaufland_warehouse');
        }
        if (isset($merchant['vat_indicator'])) {
            $vat = $merchant['vat_indicator'];
            if (!is_string($vat) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $vat)) {
                throw new Failure('invalid_kaufland_vat_indicator');
            }
            $payload['vat_indicator'] = $vat;
        }
        $product = null;
        if (isset($merchant['category']) || isset($merchant['product_attributes'])) {
            $category = $this->text($merchant['category'] ?? null, 250, 'invalid_kaufland_listing_category');
            $attributes = $this->attributes($merchant['product_attributes'] ?? []);
            if (isset($row['brand']) && !isset($attributes['brand'])) {
                $attributes['brand'] = [$this->text($row['brand'], 250, 'invalid_kaufland_brand')];
            }
            $product = ['ean' => [$ean], 'attributes' => [
                'title' => [$title], 'description' => [$description], 'category' => [$category], 'picture' => $images,
            ] + $attributes];
        }
        return $values + ['ean' => $ean, 'storefront' => $storefront, 'locale' => $locale, 'payload' => $payload, 'product' => $product];
    }

    public function check(array $settings, array $plan): array
    {
        $checked = $this->preflight($settings, $plan, true);
        return $this->result($checked['state'], $checked['code']);
    }

    public function advance(array $settings, array $plan, array $receipt): array
    {
        if ($receipt !== [] && (($receipt['step'] ?? '') !== 'product_ready' || !empty($receipt['interrupted']))) {
            return $this->result('unconfirmed', 'kaufland_observation_required', $receipt);
        }
        $checked = $this->preflight($settings, $plan);
        if ($checked['state'] !== 'ready') {
            return $this->result($checked['state'], $checked['code'], $receipt);
        }
        $productId = $checked['receipt']['product_id'] ?? null;
        if ($receipt !== [] && $productId !== ($receipt['product_id'] ?? null)) {
            return $this->result('conflict', 'kaufland_product_identity_changed', $receipt);
        }
        if ($productId !== null) {
            return $this->createUnit($settings, $plan, $productId);
        }
        $receipt = ['step' => 'product_submitted'];
        try {
            $response = $this->send($settings, 'PUT', '/product-data', ['locale' => $plan['locale']], $plan['product']);
        } catch (Failure $failure) {
            return $this->writeFailure($failure, 'kaufland_product_data_rejected', $receipt);
        }
        if (!in_array($response->getStatusCode(), [200, 201, 202, 204], true)) {
            return $this->result('unconfirmed', 'kaufland_product_submission_unknown', $receipt);
        }
        return $this->result('pending', 'kaufland_product_submitted', $receipt);
    }

    public function observe(array $settings, array $plan, array $receipt): array
    {
        if (isset($receipt['offer_id'])) {
            return $this->readUnit($settings, $plan, $receipt);
        }
        if (empty($receipt['interrupted']) && in_array($receipt['step'] ?? null, ['product_submitted', 'product_ready'], true)) {
            return $this->readProduct($settings, $plan, $receipt);
        }
        $found = $this->hasUnit($settings, $plan);
        return $this->result('unconfirmed', $found ? 'kaufland_unowned_unit_found' : 'kaufland_creation_unconfirmed', $receipt);
    }

    private function preflight(array $settings, array $plan, bool $allStorefronts = false): array
    {
        if ($this->hasUnit($settings, $plan, $allStorefronts)) {
            return $this->result('conflict', 'kaufland_sku_exists');
        }
        $catalog = $this->catalog($settings, $plan);
        if ($catalog !== null) {
            if (!$this->eligible($catalog, $plan)) {
                return $this->result('conflict', 'kaufland_product_not_eligible');
            }
            $productId = $this->id($catalog['id_product'] ?? null, 'invalid_kaufland_product_id');
            return $this->result('ready', 'kaufland_unit_ready', ['product_id' => $productId]);
        }
        if ($plan['product'] === null) {
            return $this->result('rejected', 'kaufland_new_product_attributes_required');
        }
        if ($this->productStatus($settings, $plan) !== null) {
            return $this->result('conflict', 'kaufland_seller_product_data_exists');
        }
        return $this->result('ready', 'kaufland_product_data_ready');
    }

    private function createUnit(array $settings, array $plan, string $productId): array
    {
        $receipt = ['step' => 'unit_submitted', 'product_id' => $productId];
        $query = ['storefront' => $plan['storefront']];
        if ($this->hasUnit($settings, $plan, true)) {
            return $this->result('conflict', 'kaufland_sku_exists');
        }
        try {
            $response = $this->send($settings, 'POST', '/units', $query, $plan['payload'] + ['id_product' => (int)$productId]);
        } catch (Failure $failure) {
            return $this->writeFailure($failure, 'kaufland_unit_rejected', $receipt);
        }
        $unitId = null;
        if ($response->getStatusCode() === 200) {
            $body = json_decode((string)$response->getBody(), true, 32, JSON_BIGINT_AS_STRING);
            $unit = $body['data'] ?? null;
            if (is_array($unit) && $this->matchesUnitIdentity($unit, $plan, $receipt)) {
                $unitId = $this->tryId($unit['id_unit'] ?? null);
            }
        } elseif ($response->getStatusCode() === 201) {
            $unitId = $this->locationId($settings, $plan['storefront'], $response);
        }
        if ($unitId === null) {
            return $this->result('unconfirmed', 'kaufland_unit_id_unconfirmed', $receipt);
        }
        $receipt['offer_id'] = $unitId;
        return $this->result('pending', 'kaufland_unit_submitted', $receipt);
    }

    private function readProduct(array $settings, array $plan, array $receipt): array
    {
        $status = $this->productStatus($settings, $plan);
        if ($status === null || in_array($status['update_status'] ?? null, ['PENDING', 'IN_PROGRESS'], true)) {
            return $this->result('pending', 'kaufland_product_pending', $receipt);
        }
        if (in_array($status['update_status'] ?? null, ['FAIL', 'ABORTED'], true)
            || in_array($status['product_not_ready_reason'] ?? null, ['BLACKLISTED', 'MISSING_ATTRIBUTES', 'PORN_FORBIDDEN', 'PROCESSING_FAILED'], true)
        ) {
            return $this->result('rejected', 'kaufland_product_data_rejected', $receipt);
        }
        if (($status['update_status'] ?? null) !== 'SUCCESS' || ($status['product_ready'] ?? false) !== true) {
            return $this->result('pending', 'kaufland_product_pending', $receipt);
        }
        $catalog = $this->catalog($settings, $plan);
        if ($catalog === null) {
            return $this->result('pending', 'kaufland_catalog_visibility_pending', $receipt);
        }
        $productId = $this->tryId($status['id_product'] ?? null);
        if ($productId === null || $productId !== $this->tryId($catalog['id_product'] ?? null) || !$this->eligible($catalog, $plan)) {
            return $this->result('unconfirmed', 'kaufland_product_identity_mismatch', $receipt);
        }
        $receipt['step'] = 'product_ready';
        $receipt['product_id'] = $productId;
        return $this->result('action_required', 'kaufland_product_ready_for_unit', $receipt);
    }

    private function readUnit(array $settings, array $plan, array $receipt): array
    {
        $id = $this->id($receipt['offer_id'] ?? null, 'invalid_kaufland_unit_id');
        $unit = $this->lookup($settings, '/units/' . $id, ['storefront' => $plan['storefront']]);
        if ($unit === null) {
            return $this->result('pending', 'kaufland_unit_not_visible_yet', $receipt);
        }
        if ($this->tryId($unit['id_unit'] ?? null) !== $id || !$this->matchesUnitIdentity($unit, $plan, $receipt)
            || ($unit['fulfillment_type'] ?? null) !== 'fulfilled_by_merchant'
            || ($unit['currency'] ?? null) !== substr($plan['price'], -3) || ($unit['condition'] ?? null) !== $plan['payload']['condition']
            || $this->tryId($unit['id_shipping_group'] ?? null) !== (string)$plan['payload']['id_shipping_group']
            || (isset($plan['payload']['id_warehouse']) && $this->tryId($unit['id_warehouse'] ?? null) !== (string)$plan['payload']['id_warehouse'])
        ) {
            return $this->result('unconfirmed', 'kaufland_unit_identity_mismatch', $receipt);
        }
        if (($unit['listing_price'] ?? null) !== $plan['payload']['listing_price']
            || ($unit['price'] ?? null) !== $plan['payload']['listing_price']
            || Offer::quantity($unit['amount'] ?? null) !== $plan['quantity']
        ) {
            return $this->result('unconfirmed', 'kaufland_price_or_stock_mismatch', $receipt);
        }
        if (($unit['is_live'] ?? false) !== true) {
            return $this->result('pending', 'kaufland_unit_not_live', $receipt);
        }
        $receipt['step'] = 'active';
        return $this->result('active', 'kaufland_listing_verified', $receipt);
    }

    private function hasUnit(array $settings, array $plan, bool $allStorefronts = false): bool
    {
        $storefronts = [$plan['storefront']];
        if ($allStorefronts) {
            // Units with the same SKU can share stock across seller storefronts.
            $available = $this->data($this->send($settings, 'GET', '/info/storefront', []));
            if (!array_is_list($available)) {
                throw new Failure('invalid_kaufland_storefront_list', true);
            }
            foreach ($available as $index => $storefront) {
                if (!is_string($storefront) || !isset(self::LOCALES[strtolower($storefront)])) {
                    throw new Failure('invalid_kaufland_storefront_list', true);
                }
                $available[$index] = strtolower($storefront);
            }
            if (!in_array($plan['storefront'], $available, true)) {
                throw new Failure('invalid_kaufland_storefront_list', true);
            }
            $storefronts = [...array_diff(array_unique($available), $storefronts), ...$storefronts];
        }
        foreach ($storefronts as $storefront) {
            $response = $this->send($settings, 'GET', '/units', ['storefront' => $storefront, 'id_offer' => $plan['sku'], 'limit' => 2]);
            $body = $this->data($response);
            if (!array_is_list($body)) {
                throw new Failure('invalid_kaufland_unit_search', true);
            }
            if ($body !== []) {
                return true;
            }
        }
        return false;
    }

    private function catalog(array $settings, array $plan): ?array
    {
        return $this->lookup($settings, '/products/ean/' . rawurlencode($plan['ean']), ['storefront' => $plan['storefront']]);
    }

    private function productStatus(array $settings, array $plan): ?array
    {
        return $this->lookup($settings, '/product-data/status/' . rawurlencode($plan['ean']), ['locale' => $plan['locale']]);
    }

    private function eligible(array $product, array $plan): bool
    {
        $market = $product['storefront'] ?? null;
        $eans = $product['eans'] ?? null;
        return is_string($market) && strtolower($market) === $plan['storefront'] && is_array($eans)
            && in_array($plan['ean'], $eans, true) && ($product['is_valid'] ?? false) === true && ($product['is_blocked'] ?? true) === false;
    }

    private function matchesUnitIdentity(array $unit, array $plan, array $receipt): bool
    {
        $market = $unit['storefront'] ?? null;
        return ($unit['id_offer'] ?? null) === $plan['sku'] && is_string($market) && strtolower($market) === $plan['storefront']
            && $this->tryId($unit['id_product'] ?? null) === ($receipt['product_id'] ?? null);
    }

    private function lookup(array $settings, string $path, array $query): ?array
    {
        try {
            $data = $this->data($this->send($settings, 'GET', $path, $query));
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return null;
            }
            throw $failure;
        }
        if (array_is_list($data)) {
            throw new Failure('invalid_kaufland_marketplace_response', true);
        }
        return $data;
    }

    private function send(array $settings, string $method, string $path, array $query, array $payload = []): ResponseInterface
    {
        $url = $this->api->baseUrl($settings) . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $this->api->request($settings, $method, $url, $payload === [] ? '' : json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function data(ResponseInterface $response): array
    {
        $decoded = json_decode((string)$response->getBody(), true, 32, JSON_BIGINT_AS_STRING);
        if ($response->getStatusCode() !== 200 || !is_array($decoded['data'] ?? null)) {
            throw new Failure('invalid_kaufland_marketplace_response', true);
        }
        return $decoded['data'];
    }

    private function writeFailure(Failure $failure, string $error, array $receipt): array
    {
        if ($failure->httpStatus === 0 || $failure->httpStatus >= 500 || $failure->httpStatus === 408) {
            return $this->result('unconfirmed', 'kaufland_mutation_outcome_unknown', $receipt);
        }
        if (in_array($failure->httpStatus, [400, 422], true)) {
            return $this->result('rejected', $error, $receipt);
        }
        throw $failure;
    }

    private function locationId(array $settings, string $storefront, ResponseInterface $response): ?string
    {
        $base = $this->api->baseUrl($settings);
        $location = $response->getHeaderLine('Location');
        if (str_starts_with($location, $base . '/')) {
            $location = substr($location, strlen($base));
        } elseif (str_starts_with($location, '/v2/')) {
            $location = substr($location, 3);
        }
        if (!preg_match('~^/units/([1-9][0-9]{0,18})/?(?:\?storefront=' . $storefront . ')?$~D', $location, $parts)) {
            return null;
        }
        return $this->tryId($parts[1]);
    }

    private function ean(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[0-9]{13,14}$/D', $value)) {
            throw new Failure('invalid_kaufland_listing_ean');
        }
        $checksum = 0;
        foreach (str_split(strrev($value)) as $index => $digit) {
            $checksum += (int)$digit * ($index % 2 === 0 ? 1 : 3);
        }
        if ($checksum === 0 || $checksum % 10 !== 0) {
            throw new Failure('invalid_kaufland_listing_ean');
        }
        return $value;
    }

    private function id(mixed $value, string $error): string
    {
        return $this->tryId($value) ?? throw new Failure($error);
    }

    private function tryId(mixed $value): ?string
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string)$value)
            || strlen((string)$value) === strlen(self::MAX_ID) && strcmp((string)$value, self::MAX_ID) > 0
        ) {
            return null;
        }
        return (string)$value;
    }

    private function condition(array $row, array $merchant): string
    {
        $condition = $row['condition'] ?? null;
        if ($condition === 'new') {
            return 'NEW';
        }
        $prefix = match ($condition) {
            'used' => 'USED', 'refurbished' => 'REFURBISHED', default => throw new Failure('invalid_kaufland_listing_condition'),
        };
        $code = $merchant['condition_code'] ?? $row['condition_code'] ?? null;
        foreach (self::GRADES as $grade) {
            if ($code === $prefix . '___' . $grade) {
                return $code;
            }
        }
        throw new Failure('invalid_kaufland_listing_condition');
    }

    private function attributes(mixed $attributes): array
    {
        if (!is_array($attributes) || count($attributes) > 100) {
            throw new Failure('invalid_kaufland_listing_attributes');
        }
        $result = [];
        foreach ($attributes as $name => $values) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $name)
                || in_array($name, ['ean', 'title', 'description', 'category', 'picture'], true)
                || !is_array($values) || !array_is_list($values) || count($values) < 1 || count($values) > 25
            ) {
                throw new Failure('invalid_kaufland_listing_attributes');
            }
            foreach ($values as $value) {
                $result[$name][] = $this->text($value, 5000, 'invalid_kaufland_attribute_value');
            }
        }
        return $result;
    }

    private function images(array $row): array
    {
        $images = [$row['image_link'] ?? null];
        if (isset($row['additional_image_link']) && $row['additional_image_link'] !== '') {
            $images = array_merge($images, array_map('trim', explode(',', $row['additional_image_link'], 17)));
        }
        if (count($images) > 16) {
            throw new Failure('invalid_kaufland_listing_image');
        }
        foreach ($images as $url) {
            if (!is_string($url) || strlen($url) > 2000 || !filter_var($url, FILTER_VALIDATE_URL)
                || !str_starts_with($url, 'https://') || parse_url($url, PHP_URL_USER) !== null
            ) {
                throw new Failure('invalid_kaufland_listing_image');
            }
        }
        return array_values(array_unique($images));
    }

    private function text(mixed $value, int $limit, string $error): string
    {
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
        ) {
            throw new Failure($error);
        }
        return trim($value);
    }

    private function result(string $state, string $code, array $receipt = []): array
    {
        return ['state' => $state, 'code' => $code, 'receipt' => $receipt];
    }
}
