<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Fixture;

use KramKit\ProductFeed\Model\Channel\Presets;

/** Synthetic catalog data for local serialization and rejection tests. */
final class Offer
{
    public static function forTemplate(string $code): array
    {
        $preset = Presets::get($code);
        $currency = $preset['currency'] ?: 'EUR';
        $row = self::base() + [
            'mobile_link' => 'https://m.example.test/cup', 'material' => 'Cotton', 'pattern' => 'Dots',
            'google_product_category' => '166', 'custom_label_0' => 'spring', 'custom_label_1' => 'regular',
            'sale_price' => "25.00 $currency", 'sale_price_effective_date' => '2032-01-01T00:00:00Z/2032-01-05T00:00:00Z',
            'expiration_date' => '2032-01-05T00:00:00Z', 'availability_date' => '2032-01-04T00:00:00Z',
            'lifestyle_image_link' => 'https://example.test/home.jpg', 'promotion_id' => 'spring',
            'size_system' => 'EU', 'size_type' => 'regular', 'multipack' => '3', 'is_bundle' => 'yes',
            'shipping_label' => 'freight', 'return_policy_label' => 'standard',
            'min_handling_time' => '1', 'max_handling_time' => '4', 'cost_of_goods_sold' => "10.50 $currency",
            'shipping_weight' => '1 kg', 'shipping_length' => '20 cm', 'shipping_height' => '12 cm', 'shipping_width' => '15 cm',
            'product_weight' => '500 g', 'product_length' => '18 cm', 'product_height' => '10 cm', 'product_width' => '12 cm',
            'variant_names' => 'Size,Color', 'variant_values' => 'M,Blue',
            'seller_name' => 'Paper Studio', 'target_countries' => 'US',
            'warehouse_id' => 'W1', 'dispatch_time' => '2', 'policy_id' => 'ABC', 'store_code' => 'outlet', 'region_id' => 'north', 'price' => "30.20 $currency",
            'shipping_cost' => "0.00 $currency", 'vat_rate' => '20', 'brand' => 'Example Studio',
            'condition_code' => 'NEW', 'size' => 'M', 'color' => 'Blue', 'gender' => 'unisex',
            'age_group' => 'adult', 'mpn' => 'GX1', 'gtin' => '9780471117094', 'isbn' => '9780471117094',
            'country' => 'DE', 'language' => 'de-DE', 'category_id' => '123', 'marketplace_id' => 'example',
            'quantity' => '3', 'lead_time' => '3', 'fulfillment_type' => 'FBR', 'delivery_code' => 'standard',
            'shipping_time' => 'In 2 days', 'product_type' => 'Cups', 'unit_price' => '3.50 EUR / 100 ml',
            'unit_pricing_measure' => '200 ml', 'unit_pricing_base_measure' => '100 ml',
            'certification' => 'EC:EPREL:123456', 'video_link' => 'https://example.test/demo.mp4',
            'additional_image_link' => 'https://example.test/cup2.jpg,https://example.test/cup3.jpg',
            'item_group_id' => 'CUP-SET',
        ];
        if ($preset['support'] === 'api') {
            $row['marketplace_id'] = '12345';
        }
        $row['condition'] = $preset['rules']['condition'] ?? $row['condition'];
        if ($code === 'glami') {
            $row['lead_time'] = '0';
        }
        $row = match ($preset['purpose'] ?? '') {
            'early' => ['availability' => 'preorder'] + $row,
            'backorder' => ['availability' => 'backorder'] + $row,
            'refurbished' => ['condition' => 'refurbished'] + $row,
            'resale' => ['condition' => 'used'] + $row,
            default => $row,
        };
        return $row;
    }

    public static function base(): array
    {
        return [
            'id' => 'CUP-42',
            'title' => 'Café 茶杯',
            'description' => "Crème \"citron\", café\r\n茶杯 et thé",
            'link' => 'https://example.test/cup',
            'image_link' => 'https://example.test/cup.jpg',
            'availability' => 'in_stock',
            'condition' => 'new',
        ];
    }
}
