<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Constraints\Factory;
use JsonSchema\Uri\UriRetriever;
use JsonSchema\Validator;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Marketplace\Walmart as Marketplace;
use KramKit\ProductFeed\Model\Remote\Failure;

class Walmart implements Provider
{
    private const MART = 'WALMART_US';
    private const MATCH = 'MP_ITEM_MATCH';
    private const NEW = 'MP_ITEM';

    public function __construct(private readonly Marketplace $api)
    {
    }

    public function plan(array $settings, array $row): array
    {
        $offer = $this->api->plan($settings, $row);
        $config = $settings['listing'] ?? [];
        $mode = $config['mode'] ?? null;
        $version = $config['spec_version'] ?? null;
        $weight = $config['shipping_weight'] ?? null;
        if (!in_array($mode, ['match', 'new'], true) || !is_string($version)
            || !preg_match('/^5\.0\.\d{8}-\d{2}_\d{2}_\d{2}-api$/D', $version)
            || !(is_int($weight) || is_float($weight) || is_string($weight) && preg_match('/^\d+(?:\.\d+)?$/D', $weight))
            || !is_finite((float)$weight) || (float)$weight <= 0
            || ($row['availability'] ?? null) !== 'in_stock' || $offer['quantity'] < 1
        ) {
            throw new Failure('invalid_walmart_listing_setup');
        }
        if (($row['condition'] ?? null) !== 'new') {
            throw new Failure('unsupported_walmart_listing_condition');
        }
        $gtin = $row['gtin'] ?? '';
        if (!is_string($gtin) || $gtin === '' || Fields::invalidReason('gtin', 'custom', ['gtin' => $gtin]) !== null) {
            throw new Failure('invalid_walmart_listing_gtin');
        }
        $gtin = str_pad($gtin, 14, '0', STR_PAD_LEFT);
        $productType = $config['product_type'] ?? null;
        if ($mode === 'new' && (!is_string($productType) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 &()\/,\x27-]{1,119}$/D', $productType))) {
            throw new Failure('invalid_walmart_listing_product_type');
        }
        $orderable = [
            'sku' => $offer['sku'], 'productIdentifiers' => ['productId' => $gtin, 'productIdType' => 'GTIN'],
            'price' => (float)$offer['amount'], 'ShippingWeight' => (float)$weight,
        ];
        if ($mode === 'match') {
            if (isset($config['orderable']) || isset($config['visible']) || $productType !== null) {
                throw new Failure('invalid_walmart_matching_attributes');
            }
            $item = ['Item' => $orderable + ['condition' => 'New']];
        } else {
            $item = $this->newItem($config, $row, $orderable, $productType);
        }
        unset($offer['payload']);
        return $offer + [
            'feed_type' => $mode === 'match' ? self::MATCH : self::NEW,
            'product_type' => $productType,
            'gtin' => $gtin,
            'payload' => [
                'MPItemFeedHeader' => ['businessUnit' => self::MART, 'locale' => 'en', 'version' => $version],
                'MPItem' => [$item],
            ],
        ];
    }

    public function check(array $settings, array $plan): array
    {
        $this->assertBinding($settings, $plan);
        if ($this->sellerItem($settings, $plan['sku']) !== null) {
            return $this->result('conflict', 'walmart_sku_exists');
        }
        if ($this->sellerItems($settings, $plan['gtin'], 'GTIN')) {
            return $this->result('conflict', 'walmart_catalog_offer_exists');
        }
        $catalog = $this->api->api($settings, 'GET', '/items/walmart/search', ['query' => [
            'gtin' => $plan['gtin'], 'responseFormat' => 'SPEC',
        ]]);
        $entries = $this->records($catalog === [] ? [] : ($catalog['items'] ?? null));
        if (count($entries) > 1 || ($entries && !in_array($entries[0]['feedType'] ?? null, [self::MATCH, self::NEW], true))) {
            throw new Failure('invalid_walmart_catalog_search', true);
        }
        $catalogType = $entries[0]['feedType'] ?? null;
        if ($plan['feed_type'] === self::MATCH && $catalogType !== self::MATCH) {
            return $this->result('conflict', 'walmart_catalog_match_unavailable');
        }
        $catalogId = $entries[0]['itemSpecPayload']['MPItem'][0]['Item']['productIdentifiers']['productId'] ?? null;
        if ($catalogType === self::MATCH && $catalogId !== null
            && (!is_string($catalogId) || str_pad($catalogId, 14, '0', STR_PAD_LEFT) !== $plan['gtin'])) {
            return $this->result('conflict', 'walmart_catalog_identity_mismatch');
        }
        if ($plan['feed_type'] === self::NEW && $catalogType === self::MATCH) {
            return $this->result('conflict', 'walmart_gtin_already_in_catalog');
        }
        if (!$this->schemaValid($settings, $plan)) {
            return $this->result('rejected', 'walmart_listing_schema_rejected');
        }
        return $this->result('ready', 'walmart_listing_ready');
    }

    public function advance(array $settings, array $plan, array $receipt): array
    {
        if (!$receipt) {
            $this->assertBinding($settings, $plan);
            if ($this->sellerItem($settings, $plan['sku']) !== null) {
                return $this->result('conflict', 'walmart_sku_exists');
            }
            $response = $this->api->api($settings, 'POST', '/feeds', [
                'query' => ['feedType' => $plan['feed_type']], 'json' => $plan['payload'],
            ]);
            if (!$this->validFeed($response['feedId'] ?? null)) {
                return $this->result('unconfirmed', 'walmart_feed_receipt_unknown');
            }
            return $this->result('pending', 'walmart_listing_feed_submitted', ['operation' => $response['feedId'], 'step' => 'feed']);
        }
        $progress = $this->observe($settings, $plan, $receipt);
        if ($progress['state'] === 'active') {
            return $this->result('pending', 'walmart_listing_readback_pending', $progress['receipt']);
        }
        if (($receipt['step'] ?? null) !== 'inventory' || $progress['state'] !== 'action_required') {
            return $progress;
        }
        $this->api->writeInventory($settings, $plan['sku'], $plan['quantity']);
        $receipt = $progress['receipt'];
        $receipt['step'] = 'verify';
        return $this->result('pending', 'walmart_inventory_submitted', $receipt);
    }

    public function observe(array $settings, array $plan, array $receipt): array
    {
        $this->assertBinding($settings, $plan);
        if (!$this->validFeed($receipt['operation'] ?? null)) {
            $item = $this->sellerItem($settings, $plan['sku']);
            return $this->result('unconfirmed', $item === null ? 'walmart_feed_unconfirmed' : 'walmart_listing_ownership_unconfirmed');
        }
        if (($receipt['step'] ?? null) === 'feed') {
            $feed = $this->feedProgress($settings, $plan, $receipt);
            if ($feed['state'] !== 'action_required') {
                return $feed;
            }
            $receipt = $feed['receipt'];
        }
        if (!in_array($receipt['step'] ?? null, ['inventory', 'verify'], true)) {
            return $this->result('unconfirmed', 'walmart_listing_step_unknown', $receipt);
        }
        $item = $this->sellerItem($settings, $plan['sku']);
        if ($item === null) {
            return $this->result('pending', 'walmart_listing_not_visible', $receipt);
        }
        $wpid = $item['wpid'] ?? null;
        $gtin = $item['gtin'] ?? null;
        if (!$this->validItem($wpid) || ($receipt['offer_id'] ?? $wpid) !== $wpid || !is_string($gtin)
            || str_pad($gtin, 14, '0', STR_PAD_LEFT) !== $plan['gtin'] || ($item['condition'] ?? null) !== 'New'
            || $plan['feed_type'] === self::NEW && ($item['productType'] ?? null) !== $plan['product_type']
        ) {
            return $this->result('unconfirmed', 'walmart_listing_identity_mismatch', $receipt);
        }
        $receipt['offer_id'] = $wpid;
        $price = Offer::money($item['price']['amount'] ?? null, $item['price']['currency'] ?? null);
        if ($price !== $plan['price']) {
            return $this->result('pending', 'walmart_listing_price_pending', $receipt);
        }
        if (in_array($item['lifecycleStatus'] ?? null, ['RETIRED', 'ARCHIVED'], true)) {
            return $this->result('rejected', 'walmart_listing_inactive', $receipt);
        }
        if (($item['lifecycleStatus'] ?? null) !== 'ACTIVE') {
            return $this->result('pending', 'walmart_listing_lifecycle_pending', $receipt);
        }
        $quantity = $this->stock($settings, $plan['sku']);
        if ($quantity === $plan['quantity'] && ($item['publishedStatus'] ?? null) === 'PUBLISHED') {
            unset($receipt['interrupted']);
            return $this->result('active', 'walmart_listing_verified', $receipt);
        }
        if (!empty($receipt['interrupted'])) {
            return $this->result('unconfirmed', 'walmart_inventory_outcome_unknown', $receipt);
        }
        if ($receipt['step'] === 'inventory' && $quantity !== $plan['quantity']) {
            return $this->result('action_required', 'walmart_listing_inventory_required', $receipt);
        }
        return $this->result('pending', 'walmart_listing_readback_pending', $receipt);
    }

    private function newItem(array $config, array $row, array $orderable, string $type): array
    {
        foreach (['title', 'description', 'image_link'] as $field) {
            if (!is_string($row[$field] ?? null) || Fields::isBlank($row[$field])) {
                throw new Failure('invalid_walmart_listing_content');
            }
        }
        $visible = [
            'productName' => $row['title'], 'shortDescription' => $row['description'], 'mainImageUrl' => $row['image_link'],
            'condition' => 'New',
        ];
        if (!empty($row['brand'])) {
            $visible['brand'] = $row['brand'];
        }
        if (!empty($row['bullet_point'])) {
            $visible['keyFeatures'] = [$row['bullet_point']];
        }
        if (!empty($row['additional_image_link'])) {
            $visible['productSecondaryImageURL'] = explode(',', $row['additional_image_link']);
        }
        foreach ([$visible['mainImageUrl'], ...($visible['productSecondaryImageURL'] ?? [])] as $image) {
            if (!str_starts_with($image, 'https://') || Fields::invalidReason('image_link', 'custom', ['image_link' => $image]) !== null) {
                throw new Failure('invalid_walmart_listing_image');
            }
        }
        $merchantOrderable = $config['orderable'] ?? [];
        $merchantVisible = $config['visible'] ?? [];
        $orderable['specProductType'] = $type;
        if (!is_array($merchantOrderable) || !is_array($merchantVisible)
            || $merchantOrderable && array_is_list($merchantOrderable) || $merchantVisible && array_is_list($merchantVisible)
            || array_intersect_key($merchantOrderable, $orderable + array_fill_keys([
                'condition', 'inventory', 'Inventory', 'inventoryQuantity', 'fulfillmentCenterID', 'variantGroupId',
                'variantAttributeNames', 'isPrimaryVariant', 'pricingStrategy', 'priceStrategy', 'preOrderAvailableOn',
            ], true))
            || array_intersect_key($merchantVisible, $visible + array_fill_keys([
                'variantGroupId', 'variantAttributeNames', 'isPrimaryVariant',
            ], true))
        ) {
            throw new Failure('invalid_walmart_listing_attributes');
        }
        return ['Orderable' => $orderable + $merchantOrderable, 'Visible' => [$type => $visible + $merchantVisible]];
    }

    private function schemaValid(array $settings, array $plan): bool
    {
        $body = ['feedType' => $plan['feed_type'], 'version' => $plan['payload']['MPItemFeedHeader']['version']];
        if ($plan['product_type'] !== null) {
            $body['productTypes'] = [$plan['product_type']];
        }
        try {
            $result = $this->api->api($settings, 'POST', '/items/spec', ['json' => $body]);
        } catch (Failure $failure) {
            if (in_array($failure->httpStatus, [400, 422], true) || $failure->reason === 'walmart_item_rejected') {
                return false;
            }
            throw $failure;
        }
        $schema = $result['schema'] ?? null;
        if (!is_array($schema) || !isset($schema['properties']['MPItemFeedHeader'], $schema['properties']['MPItem'])) {
            throw new Failure('invalid_walmart_listing_schema', true);
        }
        try {
            $schema = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
            $instance = json_decode(json_encode($plan['payload'], JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
            $retriever = new class extends UriRetriever {
                public function retrieve($uri, $baseUri = null, $translate = true)
                {
                    throw new \RuntimeException('External schema retrieval is unavailable.');
                }
            };
            $validator = new Validator(new Factory(null, $retriever));
            $validator->validate($instance, $schema, Constraint::CHECK_MODE_STRICT);
            return $validator->isValid();
        } catch (\Exception) {
            throw new Failure('invalid_walmart_listing_schema', true);
        }
    }

    private function feedProgress(array $settings, array $plan, array $receipt): array
    {
        $feed = $this->api->api($settings, 'GET', '/feeds/' . rawurlencode($receipt['operation']), [
            'query' => ['includeDetails' => 'true', 'offset' => 0, 'limit' => 2],
        ]);
        if (($feed['feedId'] ?? null) !== $receipt['operation']) {
            return $this->result('unconfirmed', 'walmart_feed_identity_mismatch', $receipt);
        }
        $status = $feed['feedStatus'] ?? null;
        if (in_array($status, ['RECEIVED', 'INPROGRESS'], true)) {
            return $this->result('pending', 'walmart_feed_processing', $receipt);
        }
        if ($status === 'ERROR') {
            return $this->result('rejected', 'walmart_feed_rejected', $receipt);
        }
        if ($status !== 'PROCESSED' || ($feed['itemsReceived'] ?? null) !== 1) {
            return $this->result('unconfirmed', 'walmart_feed_outcome_unknown', $receipt);
        }
        $items = $this->records($feed['itemDetails']['itemIngestionStatus'] ?? []);
        $item = count($items) === 1 && ($items[0]['sku'] ?? null) === $plan['sku'] ? $items[0] : [];
        $itemStatus = $item['ingestionStatus'] ?? null;
        if ($itemStatus === 'INPROGRESS') {
            return $this->result('pending', 'walmart_item_review_pending', $receipt);
        }
        if ($itemStatus === 'DATA_ERROR') {
            return $this->result('rejected', 'walmart_listing_ingestion_rejected', $receipt);
        }
        $errors = $item['ingestionErrors'] ?? [];
        if ($itemStatus !== 'SUCCESS' || ($feed['itemsSucceeded'] ?? null) !== 1
            || ($feed['itemsFailed'] ?? null) !== 0 || !in_array($errors, [[], ['ingestionError' => []]], true)
        ) {
            return $this->result('unconfirmed', 'walmart_listing_ingestion_unknown', $receipt);
        }
        if ($this->validItem($item['wpid'] ?? null)) {
            $receipt['offer_id'] = $item['wpid'];
        }
        $receipt['step'] = 'inventory';
        return $this->result('action_required', 'walmart_feed_processed', $receipt);
    }

    private function sellerItem(array $settings, string $sku): ?array
    {
        $items = $this->sellerItems($settings, $sku, 'SKU');
        if (!$items) {
            return null;
        }
        if (count($items) !== 1 || ($items[0]['sku'] ?? null) !== $sku || ($items[0]['mart'] ?? null) !== self::MART) {
            throw new Failure('invalid_walmart_listing_readback', true);
        }
        return $items[0];
    }

    private function sellerItems(array $settings, string $id, string $type): array
    {
        try {
            $result = $this->api->api($settings, 'GET', '/items/' . rawurlencode($id), ['query' => ['productIdType' => $type]]);
            return $this->records($result['ItemResponse'] ?? null);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return [];
            }
            throw $failure;
        }
    }

    private function stock(array $settings, string $sku): ?int
    {
        try {
            return $this->api->inventoryQuantity($settings, $sku);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return null;
            }
            throw $failure;
        }
    }

    private function assertBinding(array $settings, array $plan): void
    {
        foreach ($this->api->identity($settings) as $key => $value) {
            if (($plan[$key] ?? null) !== $value) {
                throw new Failure('invalid_walmart_listing_binding');
            }
        }
    }

    private function records(mixed $records): array
    {
        if (!is_array($records) || !array_is_list($records) || array_filter($records, 'is_array') !== $records) {
            throw new Failure('invalid_walmart_listing_response', true);
        }
        return $records;
    }

    private function validFeed(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_@-]{0,127}$/D', $id) === 1;
    }

    private function validItem(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Z0-9]{6,32}$/D', $id) === 1;
    }

    private function result(string $state, string $code, array $receipt = []): array
    {
        return ['state' => $state, 'code' => $code, 'receipt' => $receipt];
    }
}
