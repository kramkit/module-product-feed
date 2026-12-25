<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

use DateTimeImmutable;
use ResourceBundle;

final class Fields
{
    public const ORDER = [
        'id', 'title', 'description', 'link', 'image_link', 'availability', 'condition',
        'price', 'sale_price', 'brand', 'gtin', 'mpn', 'item_group_id', 'color', 'size',
        'material', 'pattern', 'gender', 'age_group', 'google_product_category', 'product_type',
        'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4',
    ];

    private const VARIANT_OPTIONS = ['color', 'size', 'material', 'pattern', 'gender', 'age_group'];
    private const AGE_GROUPS = ['newborn', 'infant', 'toddler', 'kids', 'adult'];
    private const PRICE_PATTERN = '/\A([0-9]+)(?:\.([0-9]{1,2}))? ([A-Z]{3})\z/';

    private const COMMON_LIMITS = [
        'link' => 2000,
        'image_link' => 2000,
        'brand' => 100,
        'color' => 100,
        'material' => 200,
        'pattern' => 100,
        'product_type' => 750,
        'shipping_label' => 100,
        'return_policy_label' => 100,
        'custom_label_0' => 100,
        'custom_label_1' => 100,
        'custom_label_2' => 100,
        'custom_label_3' => 100,
        'custom_label_4' => 100,
    ];

    private const GOOGLE_LIMITS = [
        'id' => 50,
        'title' => 150,
        'description' => 5000,
        'mpn' => 70,
        'item_group_id' => 50,
        'size' => 100,
    ];

    private const META_LIMITS = [
        'id' => 100,
        'title' => 200,
        'description' => 9999,
        'mpn' => 100,
        'item_group_id' => 100,
        'color' => 200,
        'size' => 200,
    ];

    public static function assertChannel(string $channel): void
    {
        Presets::get($channel);
    }

    public static function isRequired(string $field, string $channel): bool
    {
        return in_array($field, Presets::get($channel)['required'], true);
    }

    public static function characterLimit(string $field, string $channel): ?int
    {
        $specific = match ($channel) {
            'pricemania' => ['id' => 32, 'title' => 255][$field] ?? null,
            'vk_ads' => $field === 'description' ? 256 : null,
            'retail_rocket' => $field === 'description' ? 200 : null,
            'nosto' => ['id' => 50, 'description' => 1250, 'link' => 250, 'image_link' => 250][$field] ?? null,
            default => RetailFiles::characterLimit($channel, $field),
        };
        if ($specific !== null) {
            return $specific;
        }
        $limits = match (Presets::get($channel)['family']) {
            'google', 'microsoft' => self::GOOGLE_LIMITS,
            'meta' => self::META_LIMITS,
            'pinterest' => ['id' => 127, 'item_group_id' => 127, 'title' => 500, 'description' => 10000, 'link' => 511, 'image_link' => 511],
            'skroutz' => [
                'id' => 200, 'title' => 300, 'description' => 10000, 'image_link' => 400, 'link' => 1000,
                'product_type' => 250, 'shipping_time' => 60, 'size' => 500, 'mpn' => 80,
            ],
            'ceneo' => ['id' => 100, 'title' => 150, 'link' => 1000, 'product_type' => 255],
            'applovin' => ['id' => 64, 'item_group_id' => 64, 'title' => 1024, 'image_link' => 2048],
            'easyplatform' => ['title' => 200],
            'ebay' => ['title' => 80],
            default => [],
        };
        return $limits[$field] ?? self::COMMON_LIMITS[$field] ?? 16000;
    }

    public static function isBlank(string $value): bool
    {
        return $value === '' || preg_match('/\A[\s\p{Z}]*\z/u', $value) === 1;
    }

    public static function isSpreadsheetFormula(string $value): bool
    {
        return preg_match('/\A(?:[\s\p{Z}\p{Cf}]*[=+@\-＝＋＠－]|[\t\r\n])/u', $value) === 1;
    }

    public static function hasVariantOptions(array $values): bool
    {
        return array_intersect_key($values, array_flip(self::VARIANT_OPTIONS)) !== [];
    }

    /** Preserve the actual exported price when a destination has one price slot. */
    public static function forOutput(array $row, string $channel): array
    {
        $values = self::normalized($row, $channel);
        if (isset($values['sale_price']) && self::usesCurrentPrice($channel)) {
            $values['price'] = $values['sale_price'];
        }
        return $values;
    }

    public static function usesCurrentPrice(string $channel): bool
    {
        return in_array(Presets::get($channel)['family'], [
            'idealo', 'heureka', 'ceneo', 'skroutz', 'zbozi', 'guenstiger', 'klaviyo', 'glami', 'compari_ro', 'pricemania', 'nabava',
        ], true);
    }

    /** Preserve snapshot order and digests across column layouts. */
    public static function canonicalOrder(array $valid): array
    {
        $ordered = [];
        foreach (array_intersect_key(self::availableFieldKeys(), $valid) as $field => $_) {
            $ordered[$field] = $valid[$field];
        }
        return $ordered;
    }

    public static function normalized(array $row, string $channel): array
    {
        $values = [];
        foreach (array_intersect_key(self::availableFieldKeys(), $row) as $field => $_) {
            $value = $row[$field];
            if (is_string($value) && !self::isBlank($value) && self::isXmlText($value)
                && self::invalidNonBlankReason($field, $channel, $row, $value) === null
            ) {
                $values[$field] = $value;
            }
        }
        return $values;
    }

    public static function invalidReason(string $field, string $channel, array $row): ?string
    {
        $value = $row[$field] ?? '';
        if (!is_string($value)) {
            return 'invalid_field_type';
        }

        if (!self::isXmlText($value)) {
            return 'invalid_text_encoding';
        }

        if (self::isBlank($value)) {
            return self::isRequired($field, $channel) ? 'missing_required_field' : null;
        }

        return self::invalidNonBlankReason($field, $channel, $row, $value);
    }

    private static function isXmlText(string $value): bool
    {
        return preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', $value) === 1;
    }

    private static function availableFieldKeys(): array
    {
        static $fields;
        return $fields ??= array_fill_keys(Layout::availableFields(), true);
    }

    private static function invalidNonBlankReason(string $field, string $channel, array $row, string $value): ?string
    {
        // Keep the most recently used channel's fixed rules. Never retain row data or arbitrary field names.
        static $activeChannel;
        static $preset;
        static $limits;
        static $stockValues;
        static $httpsFields;
        if ($activeChannel !== $channel) {
            $preset = Presets::get($channel);
            $stockValues = self::availability($channel, $preset['family']);
            $limits = [];
            $httpsFields = [];
            foreach (['link', 'image_link', 'mobile_link', 'video_link', 'lifestyle_image_link'] as $name) {
                $httpsFields[$name] = self::requiresHttps($name, $channel);
            }
            $activeChannel = $channel;
        }
        if (isset(self::availableFieldKeys()[$field])) {
            $limit = $limits[$field] ??= self::characterLimit($field, $channel);
        } else {
            $limit = self::characterLimit($field, $channel);
        }
        if ($limit !== null && mb_strlen($value, 'UTF-8') > $limit) {
            return 'field_too_long';
        }

        $family = $preset['family'];
        if ($family === 'applovin' && isset($preset['fields'][$field])
            && (strpbrk($value, ",\r\n") !== false || self::isSpreadsheetFormula($value))
        ) {
            return 'invalid_catalog_cell';
        }
        if ($family === 'easyplatform' && $field === 'id' && !preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) {
            return 'invalid_catalog_id';
        }
        if ($field === 'image_link' && in_array($family, ['applovin', 'easyplatform'], true)) {
            $extension = strtolower(pathinfo((string)parse_url($value, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpeg', 'jpg', 'png'], true) && !($family === 'easyplatform' && $extension === 'webp')) {
                return 'invalid_catalog_image';
            }
        }
        if ($field === 'condition' && $family === 'easyplatform' && $value === 'refurbished') {
            return 'invalid_condition';
        }
        if ($field === 'condition' && isset($preset['rules']['condition']) && $value !== $preset['rules']['condition']) {
            return 'destination_condition';
        }
        return match ($field) {
            'id', 'mpn', 'item_group_id', 'store_code', 'region_id', 'category_id', 'marketplace_id',
            'delivery_code', 'warehouse_id', 'promotion_id', 'policy_id' => preg_match('/\A\s|\s\z|\p{C}/u', $value) === 1
                ? 'invalid_identifier' : null,
            'gtin' => self::invalidGtinReason($value, $family),
            'isbn' => self::isValidIsbn($value) ? null : 'invalid_isbn',
            'link', 'image_link', 'mobile_link', 'video_link', 'lifestyle_image_link' => self::isValidUrl($value)
                && (!$httpsFields[$field] || str_starts_with(strtolower($value), 'https://'))
                ? null : 'invalid_url',
            'additional_image_link' => self::validImageList($value, $family) ? null : 'invalid_image_list',
            'availability' => in_array($value, $stockValues, true) ? null : 'invalid_availability',
            'condition' => in_array($value, ['new', 'refurbished', 'used'], true) ? null : 'invalid_condition',
            'condition_code' => preg_match('/\A[A-Za-z0-9_-]{1,50}\z/', $value) === 1 ? null : 'invalid_marketplace_code',
            'price', 'sale_price', 'shipping_cost' => self::invalidPriceReason($value, $field, $row, $preset['currency']),
            'gender' => in_array($value, ['female', 'male', 'unisex'], true) ? null : 'invalid_gender',
            'age_group' => in_array($value, self::AGE_GROUPS, true) || ($family === 'meta'
                && in_array($value, ['all ages', 'teen'], true)) ? null : 'invalid_age_group',
            'color' => preg_match('/\A#[0-9a-f]{3,8}\z/i', $value) === 1 ? 'invalid_color' : null,
            'brand' => in_array($family, ['google', 'microsoft', 'tiktok', 'chatgpt'], true) && in_array(
                strtolower(trim($value)),
                ['n/a', 'generic', 'no brand', 'does not exist'],
                true
            ) ? 'placeholder_brand' : null,
            'google_product_category' => preg_match('/\A[+-]?[0-9]+\z/', $value) === 1
                && preg_match('/\A[1-9][0-9]*\z/', $value) !== 1 ? 'invalid_category_id' : null,
            'identifier_exists', 'is_bundle', 'adult' => in_array($value, ['yes', 'no', 'true', 'false'], true)
                ? null : 'invalid_boolean',
            'quantity', 'lead_time', 'dispatch_time', 'multipack' => self::invalidIntegerReason($value, $field, $family),
            'vat_rate' => preg_match('/\A[0-9]{1,3}(?:\.[0-9]{1,2})?\z/', $value) === 1 && (float)$value <= 100
                ? null : 'invalid_vat_rate',
            'shipping_length', 'shipping_height', 'shipping_width', 'product_length', 'product_width', 'product_height'
                => self::dimension($field, $value),
            'product_weight' => preg_match('/\A(\d+(?:\.\d+)?) *(g|kg|oz|lb)\z/', $value, $weight)
                && (float)$weight[1] > 0 && (float)$weight[1] <= 2000 ? null : 'invalid_weight',
            'min_handling_time', 'max_handling_time' => preg_match('/\A(?:0|[1-9]\d{0,3})\z/', $value)
                ? null : 'invalid_integer',
            'cost_of_goods_sold' => self::invalidPriceReason($value, $field, $row, $preset['currency'])
                ?? (isset($row['price']) && substr($value, -3) !== substr($row['price'], -3) ? 'cost_currency_mismatch' : null),
            'shipping_weight' => preg_match('/\A[0-9]+(?:\.[0-9]{1,4})? *(?:g|kg|oz|lb)\z/', $value) === 1
                && (float)$value > 0 ? null : 'invalid_weight',
            'unit_pricing_measure', 'unit_pricing_base_measure' => self::measureType($value, $field) !== null
                ? null : 'invalid_unit_measure',
            'energy_efficiency_class' => in_array($value, ['A+++', 'A++', 'A+', 'A', 'B', 'C', 'D', 'E', 'F', 'G'], true)
                ? null : 'invalid_energy_class',
            'certification' => preg_match('/\A[A-Za-z0-9_-]{1,40}:[A-Za-z0-9_-]{1,60}:[A-Za-z0-9_.-]{1,64}\z/', $value) === 1
                && (!in_array($channel, ['google_certification', 'google_patch_certification'], true) || preg_match('/\AEC:EPREL:[1-9][0-9]*\z/', $value) === 1)
                ? null : 'invalid_certification',
            'availability_date', 'expiration_date' => self::date($value) !== null ? null : 'invalid_date',
            'sale_price_effective_date' => self::validDateRange($value) ? null : 'invalid_date_range',
            'target_countries' => Discovery::countries($value) === [] ? 'invalid_target_countries' : null,
            'country' => preg_match('/\A[A-Z]{2}\z/', $value) === 1 ? null : 'invalid_country',
            'language' => preg_match('/\A[a-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}\z/', $value) === 1 ? null : 'invalid_language',
            'pickup_method' => in_array($value, ['buy', 'reserve', 'ship_to_store', 'not_supported'], true)
                ? null : 'invalid_pickup_method',
            'pickup_sla' => preg_match('/\A(?:same_day|next_day|[2-6]-day|multi-week)\z/', $value) === 1
                ? null : 'invalid_pickup_sla',
            'size_system' => in_array($value, ['AU', 'BR', 'CN', 'DE', 'EU', 'FR', 'IT', 'JP', 'MEX', 'UK', 'US'], true)
                ? null : 'invalid_size_system',
            'size_type' => in_array($value, ['regular', 'petite', 'maternity', 'plus', 'tall', 'big'], true)
                ? null : 'invalid_size_type',
            default => null,
        };
    }

    public static function requiresHttps(string $field, string $channel): bool
    {
        $family = Presets::get($channel)['family'];
        return !empty(Presets::get($channel)['rules']['https'])
            || in_array($family, ['favi', 'guenstiger'], true)
            || ($field === 'image_link' && ($family === 'skroutz' || RetailFiles::requiresHttpsImage($channel)))
            || ($field === 'link' && $channel === 'sanoma');
    }

    private static function dimension(string $field, string $value): ?string
    {
        if (!preg_match('/\A(\d+(?:\.\d+)?) *(cm|in)\z/', $value, $match)) {
            return 'invalid_dimension';
        }
        $limit = str_starts_with($field, 'product_') ? 3000 : ($match[2] === 'cm' ? 400 : 150);
        return (float)$match[1] >= 1 && (float)$match[1] <= $limit ? null : 'invalid_dimension';
    }

    public static function measureType(string $value, string $field): ?string
    {
        $number = $field === 'unit_pricing_base_measure' ? '[1-9][0-9]*' : '[0-9]+(?:\.[0-9]+)?';
        if (preg_match('/\A(' . $number . ') *(floz|pt|qt|gal|ml|cl|l|m3|oz|lb|mg|g|kg|mm|cm|m|in|ft|yd|sqft|sqm|ct)\z/', $value, $parts) !== 1
            || (float)$parts[1] <= 0
        ) {
            return null;
        }

        return match ($parts[2]) {
            'floz', 'pt', 'qt', 'gal', 'ml', 'cl', 'l', 'm3' => 'volume',
            'oz', 'lb', 'mg', 'g', 'kg' => 'weight',
            'mm', 'cm', 'm', 'in', 'ft', 'yd' => 'length',
            'sqft', 'sqm' => 'area',
            'ct' => 'count',
        };
    }

    private static function availability(string $channel, string $family): array
    {
        $rules = Presets::get($channel)['rules'] ?? [];
        if (isset($rules['stock'])) {
            return [$rules['stock']];
        }
        $specific = $rules['availability'] ?? RetailFiles::availability($channel);
        if ($specific !== null) {
            return $specific;
        }
        if ($channel === 'google_local_inventory') {
            return ['in_stock', 'out_of_stock', 'limited_availability', 'on_display_to_order'];
        }

        return match ($family) {
            'chatgpt' => ['in_stock', 'out_of_stock', 'pre_order', 'backorder', 'unknown'],
            'google' => ['in_stock', 'out_of_stock', 'preorder', 'backorder'],
            'tiktok' => ['in_stock', 'out_of_stock', 'preorder', 'available_for_order', 'discontinued'],
            'meta' => ['in_stock', 'out_of_stock', 'preorder', 'available_for_order', 'discontinued', 'pending'],
            'microsoft', 'pinterest' => ['in_stock', 'out_of_stock', 'preorder'],
            default => ['in_stock', 'out_of_stock'],
        };
    }

    private static function invalidIntegerReason(string $value, string $field, string $family): ?string
    {
        if (preg_match('/\A[0-9]{1,9}\z/', $value) !== 1 || ($field === 'multipack' && (int)$value < 2)) {
            return 'invalid_integer';
        }
        if (($field === 'quantity' && $family === 'skroutz' && strlen($value) > 8)
            || ($field === 'lead_time' && $family === 'pricemania' && (int)$value > 50 && $value !== '100')
            || ($field === 'lead_time' && $family === 'compari_ro' && (int)$value < 1)
            || ($field === 'lead_time' && $family === 'ceneo' && !in_array((int)$value, [1, 3, 7, 14, 90, 99, 110], true))
        ) {
            return 'invalid_marketplace_code';
        }

        return null;
    }

    private static function validImageList(string $value, string $family): bool
    {
        $images = explode(',', $value, 11);
        if (count($images) > 10) {
            return false;
        }
        foreach ($images as $image) {
            $image = trim($image);
            if (!self::isValidUrl($image) || ($family === 'skroutz'
                && (strlen($image) > 400 || !str_starts_with(strtolower($image), 'https://')))) {
                return false;
            }
        }
        return true;
    }

    private static function isValidIsbn(string $value): bool
    {
        if (preg_match('/\A97[89][0-9]{10}\z/', $value) === 1) {
            return self::invalidGtinReason($value, 'isbn') === null;
        }
        if (preg_match('/\A[0-9]{9}[0-9X]\z/', $value) !== 1) {
            return false;
        }

        $total = 0;
        for ($index = 0; $index < 10; $index++) {
            $total += ($value[$index] === 'X' ? 10 : (int)$value[$index]) * (10 - $index);
        }
        return $total > 0 && $total % 11 === 0;
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?:T(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?'
            . '(?:Z|[+-](?:[01][0-9]|2[0-3]):?[0-5][0-9])?)?\z/', $value, $parts) !== 1
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
        ) {
            return null;
        }
        return new DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function validDateRange(string $value): bool
    {
        $dates = explode('/', $value);
        if (count($dates) !== 2) {
            return false;
        }
        [$start, $end] = array_map(self::date(...), $dates);
        return $start !== null && $end !== null && $start < $end;
    }

    private static function isValidUrl(string $value): bool
    {
        if (
            preg_match('/\Ahttps?:\/\//i', $value) !== 1
            || preg_match('/[^\x21-\x7E]|%(?![0-9a-f]{2})/i', $value) === 1
            || strpbrk($value, '"<>\\^`{|}') !== false
            || filter_var($value, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $parts = parse_url($value);
        return is_array($parts) && !isset($parts['user']) && !isset($parts['pass'])
            && (!isset($parts['port']) || $parts['port'] > 0);
    }

    private static function invalidGtinReason(string $value, string $channel): ?string
    {
        $length = strlen($value);
        if (
            !in_array($length, $channel === 'skroutz' ? [8, 12, 13] : [8, 12, 13, 14], true)
            || preg_match('/\A[0-9]+\z/', $value) !== 1
            || trim($value, '0') === ''
        ) {
            return 'invalid_gtin_format';
        }

        $total = 0;
        $weight = 3;
        for ($index = $length - 2; $index >= 0; --$index) {
            $total += (int)$value[$index] * $weight;
            $weight = 4 - $weight;
        }

        if ((10 - $total % 10) % 10 !== (int)$value[$length - 1]) {
            return 'invalid_gtin_checksum';
        }

        $gs1Prefix = $length === 8 ? $value : substr(str_pad($value, 14, '0', STR_PAD_LEFT), 1);
        if ($channel === 'google' && preg_match('/\A(?:02|04|2|98|99)/', $gs1Prefix) === 1) {
            return 'restricted_gtin_prefix';
        }

        return null;
    }

    private static function invalidPriceReason(string $value, string $field, array $row, string $expectedCurrency): ?string
    {
        if (preg_match(self::PRICE_PATTERN, $value, $price) !== 1) {
            return 'invalid_price_format';
        }

        if (!self::isKnownCurrency($price[3])) {
            return 'invalid_currency';
        }

        if ($expectedCurrency !== '' && $price[3] !== $expectedCurrency) {
            return 'unexpected_currency';
        }

        $amount = ltrim($price[1] . str_pad($price[2], 2, '0'), '0');
        if ($amount === '' && !in_array($field, ['shipping_cost', 'cost_of_goods_sold'], true)) {
            return 'non_positive_price';
        }

        if ($field !== 'sale_price') {
            return null;
        }

        $regular = $row['price'] ?? '';
        if (!is_string($regular) || preg_match(self::PRICE_PATTERN, $regular, $basePrice) !== 1) {
            return 'sale_price_without_price';
        }

        $baseAmount = ltrim($basePrice[1] . str_pad($basePrice[2], 2, '0'), '0');
        if ($baseAmount === '' || !self::isKnownCurrency($basePrice[3])) {
            return 'sale_price_without_price';
        }

        if ($price[3] !== $basePrice[3]) {
            return 'sale_price_currency_mismatch';
        }

        // Compare minor units as strings to preserve decimal precision.
        $magnitude = strlen($amount) <=> strlen($baseAmount);
        if (($magnitude ?: strcmp($amount, $baseAmount)) >= 0) {
            return 'sale_price_not_lower';
        }

        return null;
    }

    private static function isKnownCurrency(string $currency): bool
    {
        static $known = [];
        if (!array_key_exists($currency, $known)) {
            $currencies = ResourceBundle::create('en', 'ICUDATA-curr', false)?->get('Currencies');
            $known[$currency] = !in_array($currency, ['XXX', 'XTS'], true) && $currencies?->get($currency) !== null;
        }

        return $known[$currency];
    }
}
