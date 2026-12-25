<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Marketplace\Amazon as Marketplace;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Remote\Failure;

class Amazon implements Provider
{
    private const MARKET = 'ATVPDKIKX0DER';
    private const LISTINGS = '/listings/2021-08-01/items/';
    private const CATALOG = '/catalog/2022-04-01/items';

    public function __construct(private readonly Marketplace $api)
    {
    }

    public function plan(array $settings, array $row): array
    {
        $offer = $this->api->plan($settings, $row);
        $config = $settings['listing'] ?? [];
        $mode = $config['mode'] ?? null;
        if (!in_array($mode, ['match', 'new'], true) || ($row['availability'] ?? null) !== 'in_stock' || $offer['quantity'] < 1) {
            throw new Failure('invalid_amazon_listing_setup');
        }
        $conditions = match ($row['condition'] ?? null) {
            'new' => ['new_new'],
            'used' => ['used_like_new', 'used_very_good', 'used_good', 'used_acceptable'],
            'refurbished' => ['refurbished_refurbished'],
            default => [],
        };
        $condition = $config['condition_type'] ?? (($row['condition'] ?? null) === 'new' ? 'new_new' : null);
        if (!in_array($condition, $conditions, true)) {
            throw new Failure('invalid_amazon_listing_condition');
        }

        $gtin = $row['gtin'] ?? '';
        if (!is_string($gtin) || ($mode === 'new' || $gtin !== '') && ($gtin === ''
            || Fields::invalidReason('gtin', 'custom', ['gtin' => $gtin]) !== null)) {
            throw new Failure('invalid_amazon_listing_gtin');
        }
        $productType = $mode === 'match' ? 'PRODUCT' : ($config['product_type'] ?? null);
        if (!is_string($productType) || !preg_match('/^[A-Z][A-Z0-9_]{1,79}$/D', $productType)
            || $mode === 'new' && $productType === 'PRODUCT') {
            throw new Failure('invalid_amazon_listing_product_type');
        }
        $asin = $config['asin'] ?? null;
        if ($mode === 'match' ? !$this->validAsin($asin) : $asin !== null) {
            throw new Failure('invalid_amazon_listing_asin');
        }
        $attributes = [
            'condition_type' => [$this->attribute($condition)],
            'purchasable_offer' => $offer['payload']['patches'][0]['value'],
            'fulfillment_availability' => $offer['payload']['patches'][1]['value'],
        ];
        if ($mode === 'match') {
            $attributes['merchant_suggested_asin'] = [$this->attribute($asin)];
        } else {
            $attributes += $this->catalogAttributes($row, $gtin);
        }
        $merchant = $config['attributes'] ?? [];
        if (!is_array($merchant) || array_intersect_key($merchant, $attributes)
            || array_intersect_key($merchant, array_flip([
                'merchant_suggested_asin', 'externally_assigned_product_identifier', 'child_parent_sku_relationship',
                'parentage_level', 'variation_theme',
            ]))
        ) {
            throw new Failure('invalid_amazon_listing_attributes');
        }
        foreach ($merchant as $field => $values) {
            if (!is_string($field) || !preg_match('/^[a-z][a-z0-9_]{0,127}$/D', $field)
                || !is_array($values) || !$values || !array_is_list($values) || array_filter($values, 'is_array') !== $values
            ) {
                throw new Failure('invalid_amazon_listing_attributes');
            }
            foreach ($values as $value) {
                if (!$value || array_is_list($value) || ($value['marketplace_id'] ?? self::MARKET) !== self::MARKET) {
                    throw new Failure('invalid_amazon_listing_attributes');
                }
            }
        }
        unset($offer['payload']);
        return $offer + [
            'mode' => $mode,
            'asin' => $asin,
            'gtin' => $gtin,
            'payload' => [
                'productType' => $productType,
                'requirements' => $mode === 'match' ? 'LISTING_OFFER_ONLY' : 'LISTING',
                'attributes' => $attributes + $merchant,
            ],
        ];
    }

    public function check(array $settings, array $plan): array
    {
        $this->assertBinding($settings, $plan);
        if ($this->listing($settings, $plan, 'summaries') !== null) {
            return $this->result('conflict', 'amazon_sku_exists');
        }
        if ($plan['mode'] === 'match') {
            $asin = $plan['asin'];
            $catalog = $this->catalog($settings, $asin);
            if ($catalog === null || !$this->verifyCatalogIdentity($catalog, $plan['gtin'])) {
                return $this->result('conflict', 'amazon_catalog_identity_mismatch');
            }
            $seller = $this->api->api($settings, 'GET', self::LISTINGS . $plan['account'], ['query' => [
                'marketplaceIds' => self::MARKET, 'identifiersType' => 'ASIN', 'identifiers' => $asin, 'pageSize' => 1,
            ]]);
            if ($this->resultCount($seller) > 0) {
                return $this->result('conflict', 'amazon_catalog_offer_exists');
            }
            $restrictions = $this->api->api($settings, 'GET', '/listings/2021-08-01/restrictions', ['query' => [
                'marketplaceIds' => self::MARKET, 'sellerId' => $plan['account'], 'asin' => $asin,
                'conditionType' => $plan['payload']['attributes']['condition_type'][0]['value'], 'reasonLocale' => 'en_US',
            ]]);
            if ($this->records($restrictions['restrictions'] ?? null)) {
                return $this->result('rejected', 'amazon_listing_restricted');
            }
        } else {
            $catalog = $this->api->api($settings, 'GET', self::CATALOG, ['query' => [
                'marketplaceIds' => self::MARKET, 'identifiers' => $plan['gtin'],
                'identifiersType' => strtoupper($this->identifierType($plan['gtin'])), 'pageSize' => 1,
            ]]);
            if ($this->resultCount($catalog) > 0) {
                return $this->result('conflict', 'amazon_gtin_already_in_catalog');
            }
        }
        $schema = $this->api->api($settings, 'GET', '/definitions/2020-09-01/productTypes/' . $plan['payload']['productType'], [
            'query' => [
                'sellerId' => $plan['account'], 'marketplaceIds' => self::MARKET, 'locale' => 'en_US',
                'requirements' => $plan['payload']['requirements'], 'requirementsEnforced' => 'ENFORCED',
                'parentageLevel' => 'NONE',
            ],
        ]);
        if (($schema['productType'] ?? null) !== $plan['payload']['productType']
            || ($schema['requirements'] ?? null) !== $plan['payload']['requirements']
            || ($schema['requirementsEnforced'] ?? null) !== 'ENFORCED'
        ) {
            throw new Failure('invalid_amazon_product_type_definition', true);
        }
        $preview = $this->submit($settings, $plan, true);
        if (($preview['status'] ?? null) === 'INVALID' || $this->hasIssues($preview)) {
            return $this->result('rejected', 'amazon_listing_validation_failed');
        }
        if (($preview['status'] ?? null) !== 'VALID') {
            throw new Failure('invalid_amazon_listing_preview', true);
        }
        return $this->result('ready', 'amazon_listing_ready');
    }

    public function advance(array $settings, array $plan, array $receipt): array
    {
        if ($receipt) {
            $progress = $this->observe($settings, $plan, $receipt);
            return $progress['state'] === 'active'
                ? $this->result('pending', 'amazon_listing_readback_pending', $progress['receipt'])
                : $progress;
        }
        $this->assertBinding($settings, $plan);
        if ($this->listing($settings, $plan, 'summaries') !== null) {
            return $this->result('conflict', 'amazon_sku_exists');
        }
        $response = $this->submit($settings, $plan, false);
        if (($response['status'] ?? null) === 'INVALID') {
            return $this->result('rejected', 'amazon_listing_submission_rejected');
        }
        if (($response['status'] ?? null) !== 'ACCEPTED' || !$this->validSubmission($response['submissionId'] ?? null)) {
            return $this->result('unconfirmed', 'amazon_listing_submission_unknown');
        }
        $receipt = ['operation' => $response['submissionId']];
        return $this->hasIssues($response)
            ? $this->result('rejected', 'amazon_listing_submission_issue', $receipt)
            : $this->result('pending', 'amazon_listing_submitted', $receipt);
    }

    public function observe(array $settings, array $plan, array $receipt): array
    {
        $this->assertBinding($settings, $plan);
        $listing = $this->listing($settings, $plan, 'summaries,issues,offers,fulfillmentAvailability');
        if (!$this->validSubmission($receipt['operation'] ?? null)) {
            return $this->result('unconfirmed', $listing === null ? 'amazon_submission_unconfirmed' : 'amazon_listing_ownership_unconfirmed');
        }
        if ($listing === null) {
            return $this->result('pending', 'amazon_listing_not_visible', $receipt);
        }
        if ($this->hasIssues($listing)) {
            return $this->result('rejected', 'amazon_listing_processing_issue', $receipt);
        }
        $summaries = $this->marketRecords($listing['summaries'] ?? []);
        $summary = count($summaries) === 1 ? $summaries[0] : [];
        $asin = $summary['asin'] ?? null;
        if (!$this->validAsin($asin)) {
            return $this->result('pending', 'amazon_listing_identity_not_visible', $receipt);
        }
        if (($plan['asin'] !== null && $asin !== $plan['asin']) || ($receipt['offer_id'] ?? $asin) !== $asin
            || ($summary['conditionType'] ?? null) !== $plan['payload']['attributes']['condition_type'][0]['value']
            || $plan['mode'] === 'new' && ($summary['productType'] ?? null) !== $plan['payload']['productType']
        ) {
            return $this->result('unconfirmed', 'amazon_listing_identity_mismatch', $receipt);
        }
        if ($plan['mode'] === 'new') {
            $catalog = $this->catalog($settings, $asin);
            if ($catalog === null || !$this->verifyCatalogIdentity($catalog, $plan['gtin'])) {
                return $this->result('pending', 'amazon_listing_catalog_identity_pending', $receipt);
            }
        }
        $receipt['offer_id'] = $asin;
        [$price, $quantity] = $this->api->liveValues($listing);
        $status = $summary['status'] ?? [];
        if (is_array($status) && in_array('BUYABLE', $status, true) && $price === $plan['price'] && $quantity === $plan['quantity']) {
            return $this->result('active', 'amazon_listing_verified', $receipt);
        }
        return $this->result('pending', 'amazon_listing_readback_pending', $receipt);
    }

    private function catalogAttributes(array $row, string $gtin): array
    {
        $attributes = ['externally_assigned_product_identifier' => [[
            'type' => $this->identifierType($gtin), 'value' => $gtin, 'marketplace_id' => self::MARKET,
        ]]];
        foreach (['title' => 'item_name', 'description' => 'product_description'] as $field => $attribute) {
            $value = $row[$field] ?? null;
            if (!is_string($value) || Fields::isBlank($value)) {
                throw new Failure('invalid_amazon_listing_content');
            }
            $attributes[$attribute] = [$this->attribute($value) + ['language_tag' => 'en_US']];
        }
        $images = [$row['image_link'] ?? ''];
        if (!empty($row['additional_image_link'])) {
            $images = [...$images, ...explode(',', $row['additional_image_link'])];
        }
        foreach ($images as $index => $image) {
            if ($index >= 9 || !is_string($image) || !str_starts_with($image, 'https://')
                || Fields::invalidReason('image_link', 'custom', ['image_link' => $image]) !== null) {
                throw new Failure('invalid_amazon_listing_image');
            }
            $attribute = $index === 0 ? 'main_product_image_locator' : 'other_product_image_locator_' . $index;
            $attributes[$attribute] = [['media_location' => $image, 'marketplace_id' => self::MARKET]];
        }
        foreach (['brand' => 'brand', 'bullet_point' => 'bullet_point'] as $field => $attribute) {
            if (!empty($row[$field])) {
                $attributes[$attribute] = [$this->attribute($row[$field]) + ['language_tag' => 'en_US']];
            }
        }
        return $attributes;
    }

    private function assertBinding(array $settings, array $plan): void
    {
        foreach ($this->api->identity($settings) as $key => $value) {
            if (($plan[$key] ?? null) !== $value) {
                throw new Failure('invalid_amazon_listing_binding');
            }
        }
    }

    private function attribute(string $value): array
    {
        return ['value' => $value, 'marketplace_id' => self::MARKET];
    }

    private function identifierType(string $gtin): string
    {
        return match (strlen($gtin)) {
            12 => 'upc',
            13 => 'ean',
            default => 'gtin',
        };
    }

    private function listing(array $settings, array $plan, string $include): ?array
    {
        $listing = $this->get($settings, $this->path($plan), ['marketplaceIds' => self::MARKET, 'includedData' => $include]);
        if ($listing !== null && ($listing['sku'] ?? null) !== $plan['sku']) {
            throw new Failure('invalid_amazon_listing_readback', true);
        }
        return $listing;
    }

    private function catalog(array $settings, string $asin): ?array
    {
        $catalog = $this->get($settings, self::CATALOG . '/' . $asin, [
            'marketplaceIds' => self::MARKET, 'includedData' => 'summaries,identifiers',
        ]);
        if ($catalog !== null && ($catalog['asin'] ?? null) !== $asin) {
            throw new Failure('invalid_amazon_catalog_readback', true);
        }
        return $catalog;
    }

    private function get(array $settings, string $path, array $query): ?array
    {
        try {
            return $this->api->api($settings, 'GET', $path, ['query' => $query]);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return null;
            }
            throw $failure;
        }
    }

    private function submit(array $settings, array $plan, bool $preview): array
    {
        $query = ['marketplaceIds' => self::MARKET, 'issueLocale' => 'en_US', 'includedData' => 'issues'];
        if ($preview) {
            $query['mode'] = 'VALIDATION_PREVIEW';
        }
        $response = $this->api->api($settings, 'PUT', $this->path($plan), ['query' => $query, 'json' => $plan['payload']]);
        if (($response['sku'] ?? null) !== $plan['sku']) {
            throw new Failure('invalid_amazon_listing_response', true);
        }
        return $response;
    }

    private function path(array $plan): string
    {
        return self::LISTINGS . $plan['account'] . '/' . rawurlencode($plan['sku']);
    }

    private function verifyCatalogIdentity(array $catalog, string $gtin): bool
    {
        if (count($this->marketRecords($catalog['summaries'] ?? [])) !== 1) {
            return false;
        }
        if ($gtin === '') {
            return true;
        }
        $marketIdentifiers = $this->marketRecords($catalog['identifiers'] ?? []);
        foreach ($this->records($marketIdentifiers[0]['identifiers'] ?? []) as $identifier) {
            $value = $identifier['identifier'] ?? null;
            if (in_array($identifier['identifierType'] ?? null, ['GTIN', 'UPC', 'EAN'], true)
                && is_string($value) && str_pad($value, 14, '0', STR_PAD_LEFT) === str_pad($gtin, 14, '0', STR_PAD_LEFT)
            ) {
                return true;
            }
        }
        return false;
    }

    private function resultCount(array $response): int
    {
        $count = $response['numberOfResults'] ?? null;
        if (!is_int($count) || $count < 0) {
            throw new Failure('invalid_amazon_listing_search', true);
        }
        return $count;
    }

    private function marketRecords(mixed $records): array
    {
        return array_values(array_filter($this->records($records), static fn(array $entry): bool =>
            ($entry['marketplaceId'] ?? null) === self::MARKET));
    }

    private function records(mixed $records): array
    {
        if (!is_array($records) || !array_is_list($records) || array_filter($records, 'is_array') !== $records) {
            throw new Failure('invalid_amazon_listing_response', true);
        }
        return $records;
    }

    private function hasIssues(array $response): bool
    {
        foreach ($this->records($response['issues'] ?? []) as $issue) {
            if (($issue['severity'] ?? null) === 'ERROR') {
                return true;
            }
            if (!in_array($issue['severity'] ?? null, ['INFO', 'WARNING'], true)) {
                throw new Failure('invalid_amazon_listing_issue', true);
            }
        }
        return false;
    }

    private function validAsin(mixed $asin): bool
    {
        return is_string($asin) && preg_match('/^[A-Z0-9]{10}$/D', $asin) === 1;
    }

    private function validSubmission(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1;
    }

    private function result(string $state, string $code, array $receipt = []): array
    {
        return ['state' => $state, 'code' => $code, 'receipt' => $receipt];
    }
}
