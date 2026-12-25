<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use KramKit\ProductFeed\Model\Builder\Rules;
use KramKit\ProductFeed\Model\Campaign\Campaign;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Publication\Quality;
use KramKit\ProductFeed\Model\Publication\Schedule;
use KramKit\ProductFeed\Model\Channel\Presets;
use Magento\Framework\Exception\LocalizedException;

/** The same validated, non-executable mapping language is used by Admin, CLI and cron. */
class Definition
{
    public function defaults(int $storeId, array $attributes): array
    {
        $mapping = [
            'title' => 'name|parent.name',
            'description' => 'description|short_description|parent.description|parent.short_description',
            'condition' => '=new',
            'availability' => '',
            'brand' => '',
            'gtin' => '',
            'mpn' => '',
            'color' => '',
            'size' => '',
            'material' => '',
            'pattern' => '',
            'gender' => '',
            'age_group' => '',
            'google_product_category' => '',
            'product_type' => '',
            'custom_label_0' => '',
            'custom_label_1' => '',
            'custom_label_2' => '',
            'custom_label_3' => '',
            'custom_label_4' => '',
        ];
        $mapping += array_fill_keys(Presets::extraFields(), '');
        if (isset($attributes['condition'])) {
            $mapping['condition'] = 'condition';
        }
        foreach (['brand', 'gtin', 'mpn', 'color', 'size', 'material', 'pattern', 'gender', 'age_group'] as $field) {
            $codes = match ($field) {
                'brand' => ['brand', 'manufacturer'],
                'gtin' => ['gtin', 'ean', 'upc'],
                default => [$field],
            };
            $available = array_values(array_intersect($codes, array_keys($attributes)));
            if (in_array($field, ['brand', 'material', 'pattern', 'gender', 'age_group'], true)) {
                $available = array_merge($available, array_map(static fn($code) => 'parent.' . $code, $available));
            }
            $mapping[$field] = implode('|', $available);
        }

        return [
            'name' => '', 'store_id' => $storeId, 'channel' => 'google', 'format' => 'xml',
            'interval' => 0, 'stock' => 'all', 'variants' => 'all', 'min_price' => '', 'max_price' => '',
            'sku_prefix' => '', 'category_ids' => '', 'category_map' => '', 'min_percent' => 0,
            'value_map' => '', 'rules' => '', 'layout' => '',
            'min_offers' => 1, 'max_removed' => 20, 'price_delta' => 30, 'max_price_changes' => 15,
            'max_stock_changes' => 35, 'interval_minutes' => 0, 'condition_confirmed' => 0,
            'identifier_policy' => 'warn', 'strict' => 0, 'after_import' => 0, 'alerts' => 1,
            'schedule_times' => '', 'schedule_cron' => '', 'listing_data' => '', 'listing_source' => '', 'schedule_zone' => 'UTC', 'schedule_days' => '1,2,3,4,5,6,7',
            'quality_limits' => '', 'refresh_minutes' => 0, 'review_required' => 0, 'gallery_limit' => 0, 'image_max_edge' => 0,
            'attribution_enabled' => 0, 'repair_enabled' => 0, 'limit_to_salable' => 0,
            'mapping' => $mapping,
        ] + Campaign::defaults() + Supplement::defaults();
    }

    public function validate(array $input, array $stores, array $attributes): array
    {
        $d = $this->defaults(0, $attributes);
        if (
            array_diff_key($input, $d) || !is_array($input['mapping'] ?? [])
            || array_diff_key($input['mapping'] ?? [], $d['mapping'])
        ) {
            throw new LocalizedException(__('Check the profile fields and mapping names.'));
        }
        foreach ($input as $key => $value) {
            if ($key === 'supplement_data' || $key === 'supplement_copy_data') {
                if (!is_string($value) || strlen($value) > 2097152 || !mb_check_encoding($value, 'UTF-8')) {
                    throw new LocalizedException(__('Supply UTF-8 supplemental data of at most 2 MiB.'));
                }
                $d[$key] = $value;
            } elseif ($key !== 'mapping') {
                $limit = match ($key) {
                    'rules', 'layout' => 64000,
                    'listing_data' => 262144,
                    'category_map', 'value_map', 'quality_limits' => 16000,
                    default => 1024,
                };
                $d[$key] = $this->text($value, $limit);
            }
        }
        if ($d['name'] === '' || mb_strlen($d['name']) > 120) {
            throw new LocalizedException(__('Enter a profile name of up to 120 characters.'));
        }
        $percentages = ['min_percent', 'max_removed', 'price_delta', 'max_price_changes', 'max_stock_changes'];
        $integers = ['store_id', 'interval', 'interval_minutes', 'min_offers', 'condition_confirmed',
            'strict', 'after_import', 'alerts', 'refresh_minutes', 'review_required', 'gallery_limit', 'image_max_edge', 'attribution_enabled', 'repair_enabled',
            'limit_to_salable'];
        foreach (array_merge($integers, $percentages) as $key) {
            if (!ctype_digit((string)$d[$key])) {
                throw new LocalizedException(__('Enter a whole number for %1.', $key));
            }
            if (strlen((string)$d[$key]) > 10 || (int)$d[$key] > 2147483647) {
                throw new LocalizedException(__('Enter a smaller number for %1.', $key));
            }
            $d[$key] = (int)$d[$key];
        }
        if ($d['store_id'] < 1 || !isset($stores[$d['store_id']])) {
            throw new LocalizedException(__('Select an active store view.'));
        }
        foreach ($percentages as $key) {
            if ($d[$key] > 100) {
                throw new LocalizedException(__('Enter a percentage from 0 to 100 for %1.', $key));
            }
        }
        if ($d['min_offers'] < 1 || $d['price_delta'] < 1 || ($d['interval'] && $d['interval_minutes'])) {
            throw new LocalizedException(__('Use positive offer and price thresholds and only one schedule interval.'));
        }
        foreach (
            [
            'channel' => array_keys(Presets::all()), 'format' => array_keys(Presets::formats()),
            'stock' => ['all', 'in_stock'], 'interval_minutes' => [0, 5, 15, 30],
            'condition_confirmed' => [0, 1], 'strict' => [0, 1], 'alerts' => [0, 1], 'after_import' => [0, 1],
            'review_required' => [0, 1], 'attribution_enabled' => [0, 1], 'repair_enabled' => [0, 1],
            'limit_to_salable' => [0, 1], 'refresh_minutes' => [0, 2], 'gallery_limit' => range(0, 10),
            'image_max_edge' => Catalog\Rendition::SIZES,
            'identifier_policy' => ['warn', 'require'],
            'variants' => ['all', 'variants', 'standalone'], 'interval' => [0, 1, 6, 12, 24],
            ] as $key => $choices
        ) {
            if (!in_array($d[$key], $choices, true)) {
                throw new LocalizedException(__('Select a supported value for %1.', $key));
            }
        }
        foreach (['min_price', 'max_price'] as $key) {
            if ($d[$key] !== '' && !preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D', $d[$key])) {
                throw new LocalizedException(__('Use a nonnegative price with a decimal point for %1.', $key));
            }
        }
        if ($d['min_price'] !== '' && $d['max_price'] !== '' && (float)$d['min_price'] > (float)$d['max_price']) {
            throw new LocalizedException(__('The minimum price cannot exceed the maximum price.'));
        }
        $ids = array_map('trim', explode(',', $d['category_ids']));
        if ($d['category_ids'] !== '' && array_filter($ids, static fn($v) => !preg_match('/^[1-9]\d{0,9}$/D', $v))) {
            throw new LocalizedException(__('Enter category IDs as positive integers separated by commas.'));
        }
        $d['category_ids'] = implode(',', array_unique($ids));
        $this->categories($d['category_map']);
        $this->values($d['value_map']);
        foreach ($d['mapping'] as $key => $default) {
            $value = $this->text($input['mapping'][$key] ?? $default, 500);
            if ($value === '' && in_array($key, ['title', 'description', 'condition'], true)) {
                throw new LocalizedException(__('Map the %1 field.', $key));
            }
            $parts = array_map('trim', explode('|', $value));
            foreach ($parts as $index => $part) {
                if ($value === '' || ($part !== '=' && str_starts_with($part, '=') && $index === count($parts) - 1)) {
                    continue;
                }
                $code = str_starts_with($part, 'parent.') ? substr($part, 7) : $part;
                if (!isset($attributes[$code]) || !preg_match('/^[a-z][a-z0-9_]*$/D', $code)) {
                    throw new LocalizedException(__('Invalid source %2 for %1.', $key, $part));
                }
            }
            $d['mapping'][$key] = implode('|', $parts);
        }
        $preset = Presets::get($d['channel']);
        $listing = ($preset['purpose'] ?? '') === 'listing';
        if ($listing) {
            $d['listing_data'] = Listing\Options::normalize($d['listing_data']);
            $d['review_required'] = 1;
            $d['limit_to_salable'] = 1;
            $d['stock'] = 'in_stock';
        } elseif ($d['listing_data'] !== '') {
            throw new LocalizedException(__('Use listing attributes only with a new marketplace listing profile.'));
        }
        if ($d['listing_source'] !== '') {
            if (!str_ends_with($d['channel'], '_sync') || $preset['support'] !== 'api'
                || !preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $d['listing_source']) || $d['mapping']['marketplace_id'] !== '') {
                throw new LocalizedException(__('Use a seller connection name on a price and stock profile with an empty marketplace ID mapping.'));
            }
            $d['limit_to_salable'] = 1;
        }
        if ($preset['support'] === 'api') {
            if ($d['format'] !== 'jsonl' || $d['layout'] !== '' || $d['refresh_minutes']
                || (!$listing && $d['stock'] !== 'all') || $d['mapping']['availability'] !== '') {
                throw new LocalizedException(__('Use full generation, default JSON Lines and native availability. Price and stock updates require all stock states.'));
            }
            $d['strict'] = 1;
        } elseif ($d['limit_to_salable']) {
            throw new LocalizedException(__('The salable quantity limit requires a marketplace API profile.'));
        }
        if ($d['channel'] === 'google_local_inventory' && $d['mapping']['availability'] === '') {
            throw new LocalizedException(__('Map stock availability for this location before exporting local inventory.'));
        }
        $d['rules'] = (new Rules())->normalize($d['rules'], $attributes, $d['mapping']);
        $d['layout'] = Presets::layout($d['channel'], $d['format'], $d['layout']);
        if ($d['attribution_enabled'] && ($d['refresh_minutes']
            || !isset(Channel\Layout::resolve($d['channel'], $d['format'], $d['layout'])['fields']['link']))) {
            throw new LocalizedException(__('Click attribution requires product links and full generation.'));
        }
        if ($d['review_required'] && $d['refresh_minutes']) {
            throw new LocalizedException(__('Choose either manual publication approval or fast inventory refresh.'));
        }
        $d = Schedule::normalize($d);
        $d = Quality::normalize($d);
        $d = Campaign::normalize($d);
        return Supplement::normalize($d);
    }

    public function values(string $text): array
    {
        $map = [];
        $allowed = ['availability', 'condition', 'gender', 'age_group', 'color', 'size', 'pattern', 'material',
            'brand', 'product_type'];
        foreach (preg_split('/\R/u', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$field, $pair] = array_map('trim', array_pad(explode(':', $line, 2), 2, ''));
            [$source, $target] = array_map('trim', array_pad(explode('=', $pair, 2), 2, ''));
            if (
                !in_array($field, $allowed, true) || $source === '' || $target === ''
                || isset($map[$field][$source]) || mb_strlen($target) > 500
            ) {
                throw new LocalizedException(__('Use one unique value per line, for example gender:Men=male.'));
            }
            $map[$field][$source] = $target;
        }
        return $map;
    }

    public function categories(string $text): array
    {
        $map = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$id, $value] = array_map('trim', array_pad(explode('=', $line, 2), 2, ''));
            if (!preg_match('/^[1-9]\d{0,9}$/D', $id) || $value === '' || mb_strlen($value) > 750 || isset($map[$id])) {
                throw new LocalizedException(__('Use a unique category per line, such as 12=Apparel.'));
            }
            $map[(int)$id] = $value;
        }
        return $map;
    }

    public function attributes(array $definition): array
    {
        $codes = (new Rules())->attributes($definition['rules'] ?? '');
        if (!empty($definition['repair_enabled'])) {
            array_push($codes, 'short_description', 'name');
        }
        foreach ($definition['mapping'] as $expr) {
            foreach (explode('|', $expr) as $part) {
                if ($part !== '' && $part[0] !== '=') {
                    $codes[] = str_starts_with($part, 'parent.') ? substr($part, 7) : $part;
                }
            }
        }
        return array_values(array_unique($codes));
    }

    private function text(mixed $value, int $limit): string
    {
        if (
            (!is_string($value) && !is_int($value) && !is_float($value))
            || !mb_check_encoding((string)$value, 'UTF-8') || mb_strlen((string)$value) > $limit
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', (string)$value)
        ) {
            throw new LocalizedException(__('A profile value is too long or contains invalid text.'));
        }
        return trim((string)$value);
    }
}
