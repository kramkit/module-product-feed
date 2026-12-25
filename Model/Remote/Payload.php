<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Presets;

class Payload
{
    private const TEXT = [
        'title' => 'title', 'description' => 'description', 'link' => 'link', 'image_link' => 'imageLink',
        'brand' => 'brand', 'mpn' => 'mpn', 'item_group_id' => 'itemGroupId',
        'color' => 'color', 'size' => 'size', 'material' => 'material', 'pattern' => 'pattern',
        'google_product_category' => 'googleProductCategory', 'custom_label_0' => 'customLabel0',
        'custom_label_1' => 'customLabel1', 'custom_label_2' => 'customLabel2',
        'custom_label_3' => 'customLabel3', 'custom_label_4' => 'customLabel4',
    ];
    private const STOCK = [
        'in_stock' => true, 'out_of_stock' => true, 'preorder' => true, 'backorder' => true,
        'available_for_order' => true, 'discontinued' => true, 'pending' => true,
    ];
    private const CONDITION = ['new' => true, 'refurbished' => true, 'used' => true];

    public function build(string $type, array $row): array
    {
        foreach ($row as $value) {
            if (!is_string($value)) {
                throw new Failure('invalid_offer_field');
            }
        }
        foreach (Presets::measurementFields() as $field) {
            if (!isset($row[$field]) || $row[$field] === '') {
                continue;
            }
            if ($type !== 'google') {
                throw new Failure('unsupported_offer_field');
            }
            if (Fields::invalidReason($field, 'google', $row) !== null) {
                throw new Failure('invalid_offer_field');
            }
        }
        $required = ['id', 'title', 'description', 'link', 'image_link', 'availability', 'price'];
        if ($type === 'meta') {
            $required[] = 'condition';
        }
        foreach ($required as $key) {
            if (trim($row[$key] ?? '') === '') {
                throw new Failure('missing_offer_field');
            }
        }
        if (mb_strlen($row['id']) > ($type === 'meta' ? 100 : 50) || strlen($row['id']) > 255
            || !isset(self::STOCK[$row['availability']])
            || isset($row['condition']) && !isset(self::CONDITION[$row['condition']])
        ) {
            throw new Failure('invalid_offer_field');
        }
        foreach (['link', 'image_link'] as $key) {
            $parts = parse_url($row[$key]);
            if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            ) {
                throw new Failure('invalid_offer_url');
            }
        }
        $price = $this->money($row['price']);
        $sale = !empty($row['sale_price']) ? $this->money($row['sale_price']) : null;
        if ($sale !== null && $sale['currencyCode'] !== $price['currencyCode']) {
            throw new Failure('invalid_offer_price');
        }
        $payload = [];
        foreach (self::TEXT as $key => $destination) {
            if (isset($row[$key]) && $row[$key] !== '') {
                $payload[$type === 'google' ? $destination : $key] = $row[$key];
            }
        }
        if ($type === 'meta') {
            return $this->meta($row, $payload);
        }
        foreach (['availability' => 'availability', 'condition' => 'condition', 'gender' => 'gender', 'age_group' => 'ageGroup'] as $key => $destination) {
            if (!empty($row[$key])) {
                $payload[$destination] = strtoupper(str_replace([' ', '-'], '_', $row[$key]));
            }
        }
        $payload['price'] = $price;
        if ($sale !== null) {
            $payload['salePrice'] = $sale;
            if (!empty($row['sale_price_effective_date'])) {
                $dates = explode('/', $row['sale_price_effective_date'], 2);
                if (count($dates) !== 2 || $dates[0] === '' || $dates[1] === '') {
                    throw new Failure('invalid_offer_date');
                }
                $payload['salePriceEffectiveDate'] = ['startTime' => $this->time($dates[0]), 'endTime' => $this->time($dates[1])];
            }
        }
        if (!empty($row['gtin'])) {
            $payload['gtins'] = [$row['gtin']];
        }
        if (!empty($row['product_type'])) {
            $payload['productTypes'] = [$row['product_type']];
        }
        foreach (['identifier_exists' => 'identifierExists', 'adult' => 'adult', 'is_bundle' => 'isBundle'] as $field => $key) {
            if (isset($row[$field])) {
                $payload[$key] = in_array($row[$field], ['yes', 'true'], true);
            }
        }
        foreach (['availability_date' => 'availabilityDate', 'expiration_date' => 'expirationDate'] as $field => $key) {
            if (isset($row[$field])) {
                $payload[$key] = $this->time($row[$field]);
            }
        }
        foreach (['mobile_link' => 'mobileLink', 'size_system' => 'sizeSystem', 'multipack' => 'multipack'] as $field => $key) {
            if (isset($row[$field])) {
                $payload[$key] = $row[$field];
            }
        }
        foreach (['promotion_id' => 'promotionIds', 'product_highlight' => 'productHighlights',
            'lifestyle_image_link' => 'lifestyleImageLinks'] as $field => $key) {
            if (isset($row[$field])) {
                $payload[$key] = [$row[$field]];
            }
        }
        if (isset($row['size_type'])) {
            $payload['sizeTypes'] = [strtoupper($row['size_type'])];
        }
        if (isset($row['energy_efficiency_class'])) {
            $payload['energyEfficiencyClass'] = str_replace('+', 'P', $row['energy_efficiency_class']);
        }
        if (!empty($row['certification'])) {
            $parts = explode(':', $row['certification'], 3);
            if (count($parts) !== 3) {
                throw new Failure('invalid_offer_certification');
            }
            $payload['certifications'] = [[
                'certificationAuthority' => strtoupper($parts[0]),
                'certificationName' => strtoupper($parts[1]),
                'certificationCode' => $parts[2],
            ]];
        }
        foreach (['shipping_label' => 'shippingLabel', 'return_policy_label' => 'returnPolicyLabel',
            'min_handling_time' => 'minHandlingTime', 'max_handling_time' => 'maxHandlingTime'] as $field => $key) {
            if (isset($row[$field]) && $row[$field] !== '') {
                $payload[$key] = $row[$field];
            }
        }
        if (!empty($row['cost_of_goods_sold'])) {
            $payload['costOfGoodsSold'] = $this->money($row['cost_of_goods_sold']);
        }
        foreach (['product_weight' => 'productWeight', 'product_length' => 'productLength',
            'product_width' => 'productWidth', 'product_height' => 'productHeight',
            'shipping_length' => 'shippingLength', 'shipping_width' => 'shippingWidth',
            'shipping_height' => 'shippingHeight', 'shipping_weight' => 'shippingWeight', 'unit_pricing_measure' => 'unitPricingMeasure',
            'unit_pricing_base_measure' => 'unitPricingBaseMeasure'] as $field => $key) {
            if (isset($row[$field]) && preg_match('/^(\d+(?:\.\d+)?) *([a-z0-9]+)$/D', $row[$field], $parts)) {
                $payload[$key] = ['value' => $field === 'unit_pricing_base_measure' ? $parts[1] : (float)$parts[1], 'unit' => $parts[2]];
            }
        }
        $additional = $this->additionalImages($row);
        if ($additional) {
            $payload['additionalImageLinks'] = $additional;
        }
        return $payload;
    }

    private function meta(array $row, array $payload): array
    {
        $payload['id'] = $row['id'];
        $payload['availability'] = match ($row['availability']) {
            'preorder' => 'preorder',
            'backorder' => 'available for order',
            default => str_replace('_', ' ', $row['availability']),
        };
        $payload['condition'] = $row['condition'];
        $payload['price'] = $row['price'];
        // Meta's feed-style batch update uses an explicit empty sale price to clear an expired sale.
        $payload['sale_price'] = $row['sale_price'] ?? '';
        if (!empty($row['sale_price_effective_date']) && $payload['sale_price'] !== '') {
            $payload['sale_price_effective_date'] = $row['sale_price_effective_date'];
        }
        foreach (['gtin', 'product_type', 'gender', 'age_group', 'fb_product_category'] as $key) {
            if (!empty($row[$key])) {
                $payload[$key] = $row[$key];
            }
        }
        $additional = $this->additionalImages($row);
        if ($additional) {
            $payload['additional_image_link'] = $additional;
        }
        return $payload;
    }

    private function money(string $value): array
    {
        if (!preg_match('/^(\d{1,12})(?:\.(\d{1,6}))? ([A-Z]{3})$/D', $value, $parts)) {
            throw new Failure('invalid_offer_price');
        }
        return [
            'amountMicros' => ltrim($parts[1] . str_pad($parts[2], 6, '0'), '0') ?: '0',
            'currencyCode' => $parts[3],
        ];
    }

    private function time(string $date): string
    {
        try {
            return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format(DATE_RFC3339);
        } catch (\Exception) {
            throw new Failure('invalid_offer_date');
        }
    }

    private function additionalImages(array $row): array
    {
        return empty($row['additional_image_link'])
            ? [] : array_slice(array_values(array_filter(array_map('trim', explode(',', $row['additional_image_link'])))), 0, 10);
    }

    public static function commercialChange(string $old, string $new): bool
    {
        $previous = json_decode($old, true, 16, JSON_THROW_ON_ERROR);
        $next = json_decode($new, true, 16, JSON_THROW_ON_ERROR);
        foreach (['price', 'salePrice', 'sale_price', 'salePriceEffectiveDate', 'sale_price_effective_date', 'availability', 'quantity'] as $key) {
            if (($previous[$key] ?? null) !== ($next[$key] ?? null)) {
                return true;
            }
        }
        return false;
    }
}
