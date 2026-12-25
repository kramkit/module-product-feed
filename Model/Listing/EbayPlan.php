<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Marketplace\Ebay as Connection;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Remote\Failure;

final class EbayPlan
{
    private const LANGUAGES = [
        'EBAY_US' => 'en-US', 'EBAY_GB' => 'en-GB', 'EBAY_CA' => 'en-CA', 'EBAY_AU' => 'en-AU',
        'EBAY_DE' => 'de-DE', 'EBAY_FR' => 'fr-FR', 'EBAY_IT' => 'it-IT', 'EBAY_ES' => 'es-ES',
        'EBAY_NL' => 'nl-NL', 'EBAY_AT' => 'de-AT', 'EBAY_IE' => 'en-IE', 'EBAY_PL' => 'pl-PL',
    ];
    private const CONDITIONS = [
        'new' => [1000 => 'NEW', 1500 => 'NEW_OTHER', 1750 => 'NEW_WITH_DEFECTS'],
        'refurbished' => [
            2000 => 'CERTIFIED_REFURBISHED', 2010 => 'EXCELLENT_REFURBISHED', 2020 => 'VERY_GOOD_REFURBISHED',
            2030 => 'GOOD_REFURBISHED', 2500 => 'SELLER_REFURBISHED',
        ],
        'used' => [
            2750 => 'LIKE_NEW', 2990 => 'PRE_OWNED_EXCELLENT', 3000 => 'USED_EXCELLENT', 3010 => 'PRE_OWNED_FAIR',
            4000 => 'USED_VERY_GOOD', 5000 => 'USED_GOOD', 6000 => 'USED_ACCEPTABLE', 7000 => 'FOR_PARTS_OR_NOT_WORKING',
        ],
    ];

    public static function build(Connection $connection, array $settings, array $row): array
    {
        $target = $connection->identity($settings);
        $market = $target['marketplace'];
        $currency = $connection->currency($market);
        $offer = Offer::values($row, $currency);
        $listing = $settings['listing'] ?? null;
        if (!is_array($listing) || ($listing['reserved_sku'] ?? null) !== true) {
            throw new Failure('ebay_sku_reservation_required');
        }
        if (mb_strlen($offer['sku'], 'UTF-8') > 50 || !empty($row['marketplace_id'])) {
            throw new Failure('ebay_listing_requires_new_sku');
        }
        if (($row['availability'] ?? null) !== 'in_stock' || $offer['quantity'] < 1) {
            throw new Failure('ebay_listing_requires_stock');
        }
        $language = $listing['content_language'] ?? self::LANGUAGES[$market];
        if ($language !== self::LANGUAGES[$market] && !($market === 'EBAY_CA' && $language === 'fr-CA')) {
            throw new Failure('invalid_ebay_content_language');
        }
        $category = self::identifier($listing['category_id'] ?? $row['category_id'] ?? null, 'invalid_ebay_category');
        $location = self::text($listing['merchant_location_key'] ?? null, 36, 'invalid_ebay_location');
        if (in_array($location, ['.', '..'], true)) {
            throw new Failure('invalid_ebay_location');
        }
        $policies = [
            'fulfillmentPolicyId' => self::identifier($listing['fulfillment_policy_id'] ?? null, 'invalid_ebay_fulfillment_policy'),
            'paymentPolicyId' => self::identifier($listing['payment_policy_id'] ?? null, 'invalid_ebay_payment_policy'),
            'returnPolicyId' => self::identifier($listing['return_policy_id'] ?? null, 'invalid_ebay_return_policy'),
        ];
        [$conditionId, $condition] = self::condition($listing, $row);
        $product = self::product($listing, $row);
        $inventory = [
            'availability' => ['shipToLocationAvailability' => ['quantity' => $offer['quantity']]],
            'condition' => $condition,
            'product' => $product,
        ];
        if (isset($listing['condition_description'])) {
            if ($condition === 'NEW') {
                throw new Failure('invalid_ebay_condition_description');
            }
            $inventory['conditionDescription'] = self::text($listing['condition_description'], 1000, 'invalid_ebay_condition_description');
        }
        return $target + $offer + [
            'content_language' => $language,
            'condition_id' => $conditionId,
            'inventory' => $inventory,
            'offer' => [
                'sku' => $offer['sku'],
                'marketplaceId' => $market,
                'format' => 'FIXED_PRICE',
                'listingDuration' => 'GTC',
                'includeCatalogProductDetails' => false,
                'availableQuantity' => $offer['quantity'],
                'categoryId' => $category,
                'merchantLocationKey' => $location,
                'listingPolicies' => $policies,
                'listingDescription' => $product['description'],
                'pricingSummary' => ['price' => ['value' => $offer['amount'], 'currency' => $currency]],
            ],
        ];
    }

    private static function condition(array $listing, array $row): array
    {
        $group = $row['condition'] ?? '';
        $condition = $listing['condition_code'] ?? $row['condition_code'] ?? ($group === 'new' ? 'NEW' : null);
        $allowed = is_string($group) ? (self::CONDITIONS[$group] ?? []) : [];
        foreach ($allowed as $id => $code) {
            if ($code === $condition || ((is_int($condition) || is_string($condition)) && (string)$id === (string)$condition)) {
                return [(string)$id, $code];
            }
        }
        throw new Failure('invalid_ebay_condition');
    }

    private static function product(array $listing, array $row): array
    {
        $primary = $row['image_link'] ?? '';
        $additional = $row['additional_image_link'] ?? '';
        if (!is_string($primary) || trim($primary) === '' || !is_string($additional)) {
            throw new Failure('invalid_ebay_image');
        }
        $images = array_merge([$primary], explode(',', $additional));
        $images = array_values(array_unique(array_filter(array_map('trim', $images), static fn(string $url) => $url !== '')));
        if (count($images) > 24) {
            throw new Failure('invalid_ebay_image');
        }
        foreach ($images as $url) {
            $parts = parse_url($url);
            if (!str_starts_with($url, 'https://') || !filter_var($url, FILTER_VALIDATE_URL)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || strlen($url) > 2048
            ) {
                throw new Failure('invalid_ebay_image');
            }
        }
        $description = self::text($row['description'] ?? null, 4000, 'invalid_ebay_description', true);
        // Feed descriptions are plain text. Escape markup before passing it to eBay's HTML field.
        $description = htmlspecialchars($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (mb_strlen($description, 'UTF-8') > 4000) {
            throw new Failure('invalid_ebay_description');
        }
        $product = [
            'title' => self::text($row['title'] ?? null, 80, 'invalid_ebay_title'),
            'description' => $description,
            'imageUrls' => $images,
            'aspects' => self::variantAspects($listing, $row),
        ];
        foreach (['brand', 'mpn'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '') {
                $product[$field] = self::text($row[$field], 65, 'invalid_ebay_product_identifier');
            }
        }
        if (isset($row['gtin']) && $row['gtin'] !== '') {
            $gtin = $row['gtin'];
            if (!is_string($gtin) || !preg_match('/^(?:[0-9]{8}|[0-9]{12,14})$/D', $gtin)) {
                throw new Failure('invalid_ebay_product_identifier');
            }
            $product[strlen($gtin) === 12 ? 'upc' : 'ean'] = [$gtin];
        }
        return $product;
    }

    private static function variantAspects(array $listing, array $row): array
    {
        $aspects = $listing['aspects'] ?? [];
        if (!is_array($aspects)) {
            throw new Failure('invalid_ebay_aspects');
        }
        if (empty($row['item_group_id'])) {
            return self::aspects($aspects);
        }
        $mapping = $listing['variant_aspects'] ?? null;
        if (($listing['sell_variant_individually'] ?? null) !== true || !is_array($mapping) || $mapping === []) {
            throw new Failure('ebay_variant_requires_individual_opt_in');
        }
        foreach (['color', 'size', 'material', 'pattern'] as $field) {
            if (!empty($row[$field]) && !isset($mapping[$field])) {
                throw new Failure('ebay_variant_aspect_mapping_required');
            }
        }
        $names = [];
        foreach ($mapping as $field => $name) {
            if (!in_array($field, ['color', 'size', 'material', 'pattern'], true)) {
                throw new Failure('ebay_variant_aspect_mapping_required');
            }
            $name = self::text($name, 65, 'ebay_variant_aspect_mapping_required');
            $value = self::text($row[$field] ?? null, 65, 'ebay_variant_aspect_value_required');
            if (isset($names[$name]) || isset($aspects[$name]) && !in_array($aspects[$name], [$value, [$value]], true)) {
                throw new Failure('ebay_variant_aspect_conflict');
            }
            $names[$name] = true;
            $aspects[$name] = [$value];
        }
        return self::aspects($aspects);
    }

    private static function aspects(mixed $input): array
    {
        if (!is_array($input) || $input === [] || count($input) > 100) {
            throw new Failure('invalid_ebay_aspects');
        }
        $aspects = [];
        foreach ($input as $name => $values) {
            $name = self::text($name, 65, 'invalid_ebay_aspects');
            $values = is_string($values) ? [$values] : $values;
            if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 30 || isset($aspects[$name])) {
                throw new Failure('invalid_ebay_aspects');
            }
            $normalized = array_map(static fn($value) => self::text($value, 65, 'invalid_ebay_aspects'), $values);
            sort($normalized, SORT_STRING);
            $aspects[$name] = array_values(array_unique($normalized));
        }
        ksort($aspects, SORT_STRING);
        return $aspects;
    }

    private static function identifier(mixed $value, string $reason): string
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,39}$/D', (string)$value)) {
            throw new Failure($reason);
        }
        return (string)$value;
    }

    private static function text(mixed $value, int $limit, string $reason, bool $multiline = false): string
    {
        $value = is_string($value) ? trim($value) : '';
        $controlSample = $multiline ? str_replace(["\n", "\r", "\t"], '', $value) : $value;
        if ($value === '' || mb_strlen($value, 'UTF-8') > $limit || preg_match('/[\p{Cc}\p{Cs}]/u', $controlSample) !== 0) {
            throw new Failure($reason);
        }
        return $value;
    }
}
