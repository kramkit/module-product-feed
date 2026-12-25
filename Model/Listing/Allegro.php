<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Marketplace\Allegro as Marketplace;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Remote\Failure;
use Psr\Http\Message\ResponseInterface;

class Allegro implements Provider
{
    private const OFFER_PATH = '/sale/product-offers';
    private const OFFER_ID = '[1-9][0-9]{0,24}';
    private const UUID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
    private const LANGUAGES = ['allegro-pl' => 'pl-PL', 'allegro-sk' => 'sk-SK', 'allegro-cz' => 'cs-CZ', 'allegro-hu' => 'hu-HU'];

    public function __construct(private readonly Marketplace $api)
    {
    }

    public function plan(array $settings, array $row): array
    {
        $identity = $this->api->identity($settings);
        $merchant = $settings['listing'] ?? [];
        $values = Offer::values($row, $identity['currency']);
        $amount = $values['amount'];
        if (mb_strlen($values['sku']) > 100 || $values['quantity'] < 1 || $values['quantity'] > 999999
            || ($row['availability'] ?? null) !== 'in_stock'
        ) {
            throw new Failure('invalid_allegro_listing_stock_or_sku');
        }
        if ($identity['currency'] === 'HUF') {
            if (!preg_match('/[05]\.00$/D', $amount)) {
                throw new Failure('invalid_allegro_price_precision');
            }
            $amount = substr($amount, 0, -3);
        }
        $gtin = $this->pattern($row['gtin'] ?? null, '(?:[0-9]{8}|[0-9]{12,14})', 'invalid_allegro_listing_gtin');
        $checksum = 0;
        foreach (str_split(strrev($gtin)) as $index => $digit) {
            $checksum += (int)$digit * ($index % 2 === 0 ? 1 : 3);
        }
        if ($checksum === 0 || $checksum % 10 !== 0) {
            throw new Failure('invalid_allegro_listing_gtin');
        }
        if (!in_array($row['condition'] ?? null, ['new', 'used', 'refurbished'], true)) {
            throw new Failure('invalid_allegro_listing_condition');
        }
        $category = $this->pattern($row['category_id'] ?? null, '[A-Za-z0-9_-]{1,64}', 'invalid_allegro_listing_category');
        $title = $this->text($row['title'] ?? null, 75, 'invalid_allegro_listing_title');
        if (mb_strlen($title) < 12 || count(preg_split('/\s+/u', $title)) < 3) {
            throw new Failure('invalid_allegro_listing_title');
        }
        $description = $this->text($row['description'] ?? null, 5000, 'invalid_allegro_listing_description');
        $language = self::LANGUAGES[$identity['marketplace']];
        if (isset($row['language']) && !in_array($row['language'], [$language, substr($language, 0, 2)], true)) {
            throw new Failure('invalid_allegro_listing_language');
        }
        $images = $this->images($row, 16);
        $shippingRates = $this->pattern($merchant['shipping_rates_id'] ?? null, self::UUID, 'invalid_allegro_shipping_rates');
        $offerParameters = $this->parameters($merchant['offer_parameters'] ?? []);
        if ($offerParameters === []) {
            throw new Failure('missing_allegro_offer_parameters');
        }
        $payload = [
            'name' => $title,
            'category' => ['id' => $category],
            'language' => $language,
            'images' => $images,
            'description' => ['sections' => [['items' => [['type' => 'TEXT', 'content' => '<p>'
                . str_replace(["\r\n", "\r", "\n"], '</p><p>', htmlspecialchars($description, ENT_QUOTES, 'UTF-8')) . '</p>']]]]],
            'external' => ['id' => $values['sku']],
            'parameters' => $offerParameters,
            'location' => $this->location($merchant['location'] ?? null),
            'delivery' => ['shippingRates' => ['id' => $shippingRates]],
            'sellingMode' => ['format' => 'BUY_NOW', 'price' => ['amount' => $amount, 'currency' => $identity['currency']]],
            'stock' => ['available' => $values['quantity'], 'unit' => 'UNIT'],
            'publication' => ['status' => 'INACTIVE'],
        ];
        if (strlen(json_encode($payload['description'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 40000) {
            throw new Failure('invalid_allegro_listing_description');
        }
        foreach (['return_policy_id' => 'returnPolicy', 'implied_warranty_id' => 'impliedWarranty', 'warranty_id' => 'warranty'] as $input => $key) {
            if (isset($merchant[$input])) {
                $payload['afterSalesServices'][$key] = ['id' => $this->pattern($merchant[$input], self::UUID, 'invalid_allegro_policy')];
            }
        }
        $productEntry = [];
        foreach (['responsible_person_id' => 'responsiblePerson', 'responsible_producer_id' => 'responsibleProducer'] as $input => $key) {
            if (isset($merchant[$input])) {
                $productEntry[$key] = ['id' => $this->pattern($merchant[$input], self::UUID, 'invalid_allegro_gpsr_contact')];
            }
        }
        if (isset($productEntry['responsibleProducer'])) {
            $productEntry['responsibleProducer']['type'] = 'ID';
        }
        if (isset($merchant['safety_information'])) {
            $productEntry['safetyInformation'] = ['type' => 'TEXT', 'description' => $this->text(
                $merchant['safety_information'], 5000, 'invalid_allegro_safety_information'
            )];
        }
        $catalogId = isset($merchant['catalog_product_id'])
            ? $this->pattern($merchant['catalog_product_id'], self::UUID, 'invalid_allegro_catalog_id') : null;
        $newProduct = null;
        $gtinParameter = null;
        if (isset($merchant['product_parameters']) || isset($merchant['gtin_parameter_id'])) {
            $gtinParameter = $this->pattern($merchant['gtin_parameter_id'] ?? null, '[1-9][0-9]{0,12}', 'invalid_allegro_gtin_parameter');
            $params = $this->parameters($merchant['product_parameters'] ?? []);
            foreach ($params as $entry) {
                if ($entry['id'] === $gtinParameter) {
                    throw new Failure('duplicate_allegro_gtin_parameter');
                }
            }
            $params[] = ['id' => $gtinParameter, 'values' => [$gtin]];
            $newProduct = ['name' => $title, 'category' => ['id' => $category], 'images' => $images, 'parameters' => $params];
        }
        return $values + [
            'gtin' => $gtin, 'category' => $category, 'language' => $language, 'catalog_id' => $catalogId,
            'new_product' => $newProduct, 'gtin_parameter' => $gtinParameter, 'product_entry' => $productEntry,
            'payload' => $payload,
        ];
    }

    public function check(array $settings, array $plan): array
    {
        [$base, $token] = $this->api->authenticate($settings, true);
        $checked = $this->preflight($base, $token, $plan);
        return $this->result($checked['state'], $checked['code']);
    }

    public function advance(array $settings, array $plan, array $receipt): array
    {
        if ($receipt !== [] && (($receipt['step'] ?? '') !== 'draft_ready' || !empty($receipt['interrupted']))) {
            return $this->result('unconfirmed', 'allegro_observation_required', $receipt);
        }
        [$base, $token, $identity] = $this->api->authenticate($settings, true);
        if ($receipt !== []) {
            $observed = $this->readOffer($base, $token, $identity, $plan, $receipt);
            if ($observed['state'] !== 'action_required') {
                return $observed;
            }
            $receipt = $observed['receipt'];
            $url = $base . self::OFFER_PATH . '/' . $receipt['offer_id'];
            return $this->send($base, $token, 'PATCH', $url, ['publication' => ['status' => 'ACTIVE']], $receipt);
        }
        $preflight = $this->preflight($base, $token, $plan);
        if ($preflight['state'] !== 'ready') {
            return $preflight;
        }
        $product = $preflight['receipt']['product_id'] === null ? $plan['new_product']
            : ['id' => $preflight['receipt']['product_id']];
        $payload = $plan['payload'] + ['productSet' => [['product' => $product] + $plan['product_entry']]];
        if ($this->hasOffer($base, $token, $plan['sku'])) {
            return $this->result('conflict', 'allegro_sku_exists');
        }
        return $this->send($base, $token, 'POST', $base . self::OFFER_PATH, $payload, $preflight['receipt']);
    }

    public function observe(array $settings, array $plan, array $receipt): array
    {
        [$base, $token, $identity] = $this->api->authenticate($settings, true);
        if (!isset($receipt['offer_id'])) {
            $found = $this->hasOffer($base, $token, $plan['sku']);
            return $this->result('unconfirmed', $found ? 'allegro_unowned_offer_found' : 'allegro_creation_unconfirmed', $receipt);
        }
        if (isset($receipt['operation'])) {
            $offerId = $this->pattern($receipt['offer_id'], self::OFFER_ID, 'invalid_allegro_offer_id');
            $operation = $this->pattern($receipt['operation'], self::UUID, 'invalid_allegro_operation_id');
            $path = self::OFFER_PATH . '/' . $offerId;
            try {
                $response = $this->api->request('GET', $base . $path . '/operations/' . $operation, $token, [], [303]);
            } catch (Failure $failure) {
                if (in_array($failure->httpStatus, [400, 422], true)) {
                    return $this->result('rejected', 'allegro_operation_rejected', $receipt);
                }
                if ($failure->httpStatus === 404) {
                    return $this->result('unconfirmed', 'allegro_operation_not_found', $receipt);
                }
                throw $failure;
            }
            if ($response->getStatusCode() === 202) {
                return $this->result('pending', 'allegro_operation_pending', $receipt) + $this->retryAfter($response);
            }
            if ($response->getStatusCode() !== 303 || !in_array($response->getHeaderLine('Location'), [$base . $path, $path], true)) {
                return $this->result('unconfirmed', 'allegro_operation_location_invalid', $receipt);
            }
            unset($receipt['operation']);
        }
        return $this->readOffer($base, $token, $identity, $plan, $receipt);
    }

    private function preflight(string $base, string $token, array $plan): array
    {
        if ($this->hasOffer($base, $token, $plan['sku'])) {
            return $this->result('conflict', 'allegro_sku_exists');
        }
        $query = http_build_query(['phrase' => $plan['gtin'], 'mode' => 'GTIN', 'language' => $plan['language']], '', '&', PHP_QUERY_RFC3986);
        $search = $this->api->get($base . '/sale/products?' . $query, $token);
        $products = $search['products'] ?? null;
        if (!is_array($products) || !array_is_list($products)) {
            throw new Failure('invalid_allegro_catalog_response', true);
        }
        $foundId = null;
        $hasMore = !empty($search['nextPage']['id']);
        if ($plan['catalog_id'] !== null || count($products) === 1 && !$hasMore) {
            foreach ($products as $product) {
                $id = $product['id'] ?? null;
                if (($plan['catalog_id'] === null || $id === $plan['catalog_id']) && ($product['category']['id'] ?? null) === $plan['category']) {
                    $foundId = $this->pattern($id, self::UUID, 'invalid_allegro_catalog_response');
                    break;
                }
            }
            if ($foundId === null) {
                return $this->result('conflict', 'allegro_catalog_identity_mismatch');
            }
        } elseif ($products !== [] || $hasMore) {
            return $this->result('conflict', 'allegro_catalog_match_ambiguous');
        } else {
            if ($plan['new_product'] === null) {
                return $this->result('rejected', 'allegro_new_product_parameters_required');
            }
            $category = $this->api->get($base . '/sale/categories/' . rawurlencode($plan['category']), $token);
            if (($category['leaf'] ?? false) !== true || ($category['options']['productCreationEnabled'] ?? false) !== true) {
                return $this->result('rejected', 'allegro_category_cannot_create_product');
            }
        }
        return $this->result('ready', 'allegro_listing_ready', ['product_id' => $foundId]);
    }

    private function hasOffer(string $base, string $token, string $sku): bool
    {
        $response = $this->api->get($base . '/sale/offers?external.id=' . rawurlencode($sku) . '&limit=2', $token);
        $offers = $response['offers'] ?? null;
        if (!is_array($offers) || !array_is_list($offers)) {
            throw new Failure('invalid_allegro_offer_search', true);
        }
        return $offers !== [] || (int)($response['totalCount'] ?? 0) > 0;
    }

    private function send(string $base, string $token, string $method, string $url, array $payload, array $receipt): array
    {
        $create = $method === 'POST';
        $receipt['step'] = $create ? 'draft_submitted' : 'activation_submitted';
        try {
            $response = $this->api->request($method, $url, $token, ['json' => $payload]);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 0 || $failure->httpStatus >= 500 || $failure->httpStatus === 408) {
                return $this->result('unconfirmed', 'allegro_mutation_outcome_unknown', $receipt);
            }
            if (in_array($failure->httpStatus, [400, 422], true)) {
                return $this->result('rejected', 'allegro_listing_rejected', $receipt);
            }
            throw $failure;
        }
        if ($response->getStatusCode() === 202) {
            $location = $this->operationLocation($base, $response);
            if ($location === null || isset($receipt['offer_id']) && $receipt['offer_id'] !== $location[0]) {
                return $this->result('unconfirmed', 'allegro_operation_location_invalid', $receipt);
            }
            [$receipt['offer_id'], $receipt['operation']] = $location;
        } elseif ($create && $response->getStatusCode() === 201) {
            $body = json_decode((string)$response->getBody(), true, 32);
            $id = $body['id'] ?? null;
            $location = $response->getHeaderLine('Location');
            if (str_starts_with($location, $base . '/')) {
                $location = substr($location, strlen($base));
            }
            if (preg_match('~^' . self::OFFER_PATH . '/(' . self::OFFER_ID . ')$~D', $location, $parts)) {
                if ($id !== null && $id !== $parts[1]) {
                    return $this->result('unconfirmed', 'allegro_offer_id_mismatch', $receipt);
                }
                $id = $parts[1];
            }
            if (!is_string($id) || !preg_match('~^' . self::OFFER_ID . '$~D', $id)) {
                return $this->result('unconfirmed', 'allegro_offer_id_missing', $receipt);
            }
            $receipt['offer_id'] = $id;
        } elseif ($create || $response->getStatusCode() !== 200) {
            return $this->result('unconfirmed', 'allegro_mutation_outcome_unknown', $receipt);
        }
        return $this->result('pending', 'allegro_listing_submitted', $receipt) + $this->retryAfter($response);
    }

    private function readOffer(string $base, string $token, array $identity, array $plan, array $receipt): array
    {
        $id = $this->pattern($receipt['offer_id'] ?? null, self::OFFER_ID, 'invalid_allegro_offer_id');
        try {
            $offer = $this->api->get($base . self::OFFER_PATH . '/' . $id, $token);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return $this->result('pending', 'allegro_offer_not_visible_yet', $receipt);
            }
            throw $failure;
        }
        $product = $offer['productSet'][0]['product'] ?? [];
        $productId = $product['id'] ?? null;
        $price = $offer['sellingMode']['price'] ?? [];
        if (($offer['id'] ?? null) !== $id || ($offer['external']['id'] ?? null) !== $plan['sku']
            || ($offer['category']['id'] ?? null) !== $plan['category']
            || ($offer['publication']['marketplaces']['base']['id'] ?? null) !== $identity['marketplace']
            || ($offer['sellingMode']['format'] ?? null) !== 'BUY_NOW' || ($offer['stock']['unit'] ?? null) !== 'UNIT'
            || ($offer['delivery']['shippingRates']['id'] ?? null) !== $plan['payload']['delivery']['shippingRates']['id']
            || !is_string($productId) || !preg_match('~^' . self::UUID . '$~D', $productId)
            || count($offer['productSet']) !== 1
        ) {
            return $this->result('unconfirmed', 'allegro_offer_identity_mismatch', $receipt);
        }
        if (!isset($receipt['product_id'])) {
            $parameters = $product['parameters'] ?? [];
            if (!$this->hasGtin($parameters, $plan)) {
                $details = $this->api->get($base . '/sale/products/' . $productId . '?language=' . rawurlencode($plan['language']), $token);
                if (!$this->hasGtin($details['parameters'] ?? [], $plan)) {
                    return $this->result('unconfirmed', 'allegro_product_gtin_mismatch', $receipt);
                }
            }
            $receipt['product_id'] = $productId;
        } elseif ($receipt['product_id'] !== $productId) {
            return $this->result('unconfirmed', 'allegro_product_identity_mismatch', $receipt);
        }
        if (Offer::money($price['amount'] ?? null, $price['currency'] ?? null) !== $plan['price']
            || Offer::quantity($offer['stock']['available'] ?? null) !== $plan['quantity']
        ) {
            return $this->result('unconfirmed', 'allegro_offer_price_or_stock_mismatch', $receipt);
        }
        $status = $offer['publication']['status'] ?? null;
        if ($status === 'ACTIVE' && (in_array($receipt['step'], ['activation_submitted', 'active'], true)
            || $receipt['step'] === 'draft_ready' && !empty($receipt['interrupted']))
        ) {
            $receipt['step'] = 'active';
            unset($receipt['interrupted']);
            return $this->result('active', 'allegro_listing_verified', $receipt);
        }
        if ($status === 'INACTIVE' && in_array($receipt['step'], ['draft_submitted', 'draft_ready'], true)) {
            if (!empty($receipt['interrupted'])) {
                return $this->result('unconfirmed', 'allegro_interrupted_activation_unconfirmed', $receipt);
            }
            $receipt['step'] = 'draft_ready';
            return $this->result('action_required', 'allegro_draft_verified', $receipt);
        }
        if ($status === 'ACTIVATING' || $status === 'INACTIVE' && $receipt['step'] === 'activation_submitted') {
            return $this->result('pending', 'allegro_publication_pending', $receipt);
        }
        return $this->result('unconfirmed', 'allegro_publication_state_unexpected', $receipt);
    }

    private function hasGtin(array $parameters, array $plan): bool
    {
        foreach ($parameters as $entry) {
            if (($entry['id'] ?? null) === $plan['gtin_parameter'] && in_array($plan['gtin'], $entry['values'] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    private function operationLocation(string $base, ResponseInterface $response): ?array
    {
        $location = $response->getHeaderLine('Location');
        if (str_starts_with($location, $base . '/')) {
            $location = substr($location, strlen($base));
        }
        return preg_match('~^' . self::OFFER_PATH . '/(' . self::OFFER_ID . ')/operations/(' . self::UUID . ')$~D', $location, $parts)
            ? [$parts[1], $parts[2]] : null;
    }

    private function retryAfter(ResponseInterface $response): array
    {
        $after = $response->getHeaderLine('Retry-After');
        return ctype_digit($after) ? ['retry_after' => min(86400, (int)$after)] : [];
    }

    private function parameters(mixed $parameters): array
    {
        if (!is_array($parameters) || !array_is_list($parameters) || count($parameters) > 100) {
            throw new Failure('invalid_allegro_listing_parameters');
        }
        $result = [];
        foreach ($parameters as $parameter) {
            if (!is_array($parameter)) {
                throw new Failure('invalid_allegro_listing_parameters');
            }
            $id = $this->pattern($parameter['id'] ?? null, '[1-9][0-9]{0,12}', 'invalid_allegro_parameter_id');
            unset($parameter['id']);
            $key = array_key_first($parameter);
            if (isset($result[$id]) || count($parameter) !== 1 || !in_array($key, ['values', 'valuesIds', 'rangeValue'], true)) {
                throw new Failure('invalid_allegro_listing_parameters');
            }
            $items = $parameter[$key];
            if (!is_array($items) || $items === [] || count($items) > 50
                || ($key === 'rangeValue' ? array_keys($items) !== ['from', 'to'] : !array_is_list($items))
            ) {
                throw new Failure('invalid_allegro_listing_parameters');
            }
            foreach ($items as $index => $item) {
                $items[$index] = $this->text($item, 500, 'invalid_allegro_parameter_value');
            }
            $result[$id] = ['id' => $id, $key => $items];
        }
        return array_values($result);
    }

    private function location(mixed $value): array
    {
        if (!is_array($value)) {
            throw new Failure('invalid_allegro_location');
        }
        $result = ['countryCode' => $this->pattern($value['countryCode'] ?? null, '[A-Z]{2}', 'invalid_allegro_location'),
            'city' => $this->text($value['city'] ?? null, 50, 'invalid_allegro_location'),
            'postCode' => $this->text($value['postCode'] ?? null, 20, 'invalid_allegro_location')];
        if (isset($value['province']) || $result['countryCode'] === 'PL') {
            $result['province'] = $this->pattern($value['province'] ?? null, '[A-Z_]{2,50}', 'invalid_allegro_location');
        }
        return $result;
    }

    private function images(array $row, int $limit): array
    {
        $images = [$row['image_link'] ?? null];
        if (isset($row['additional_image_link']) && $row['additional_image_link'] !== '') {
            $images = array_merge($images, array_map('trim', explode(',', $row['additional_image_link'], $limit + 1)));
        }
        if (count($images) > $limit) {
            throw new Failure('invalid_allegro_listing_image');
        }
        foreach ($images as $url) {
            if (!is_string($url) || strlen($url) > 2000 || !filter_var($url, FILTER_VALIDATE_URL)
                || !str_starts_with($url, 'https://') || parse_url($url, PHP_URL_USER) !== null
            ) {
                throw new Failure('invalid_allegro_listing_image');
            }
        }
        return array_values(array_unique($images));
    }

    private function pattern(mixed $value, string $pattern, string $error): string
    {
        if (!is_string($value) && !is_int($value) || !preg_match('~^' . $pattern . '$~D', (string)$value)) {
            throw new Failure($error);
        }
        return (string)$value;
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
