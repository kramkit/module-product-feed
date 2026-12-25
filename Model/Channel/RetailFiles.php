<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class RetailFiles
{
    private const PRODUCT = 'id title description link image_link';
    private const RETAIL = self::PRODUCT . ' availability price';
    private const PRICED = 'id title link image_link price';
    private const STOCK = ['in_stock', 'out_of_stock'];
    private const SOCIAL_STOCK = ['in_stock', 'out_of_stock', 'available_for_order', 'preorder', 'discontinued'];

    public static function all(): array
    {
        $google = Presets::googleFields();
        $social = self::RETAIL . ' condition brand gtin mpn sale_price mobile_link item_group_id color size gender age_group '
            . 'custom_label_0 custom_label_1 custom_label_2 custom_label_3 custom_label_4';

        return [
            'snapchat' => Presets::preset('Snapchat · Product Catalog', 'csv',
                'Retail catalog for Dynamic Ads. Keep the item ID aligned with the Snap Pixel.',
                $social . ' additional_image_link google_product_category product_type',
                self::RETAIL . ' condition', 'direct', ['csv', 'tsv', 'xml'], 'meta'),
            'reddit' => Presets::preset('Reddit Ads · Product Catalog', 'csv',
                'Product catalog with ISO prices and identifiers matching your Reddit events.',
                self::PRICED . ' description availability brand google_product_category item_group_id sale_price '
                . 'sale_price_effective_date custom_label_0 custom_label_1 custom_label_2 custom_label_3 custom_label_4',
                self::PRODUCT . ' price', 'direct', ['csv', 'tsv', 'xml'], 'reddit'),
            'x_shopping' => Presets::preset('X · Shopping Manager', 'csv',
                'Retail CSV for Shopping Manager and Dynamic Product Ads.', $social,
                self::RETAIL . ' condition', 'direct', ['csv'], 'meta'),
            'criteo' => Presets::preset('Criteo · Commerce Growth', 'xml',
                'Google-format RSS catalog for a Commerce Growth Product Feed URL.', $google,
                self::RETAIL, 'direct', ['xml'], 'google'),
            'adroll' => Presets::preset('AdRoll · Dynamic Ads', 'csv',
                'Delimited product feed with product IDs matching the AdRoll Pixel.',
                'id:product_id title link image_link price description sale_price availability google_product_category brand',
                self::PRICED, 'direct', ['csv', 'tsv'], 'adroll'),
            'moloco' => Presets::preset('Moloco Ads · E-commerce', 'csv',
                'E-commerce product feed with category paths and IDs matching mobile attribution events.',
                'id:product_id title:product_title price image_link product_type:category sale_price:discounted_price '
                . 'availability condition brand adult',
                'id title price image_link product_type', 'direct', ['csv', 'tsv'], 'moloco'),
            'impact_google' => Presets::preset('impact.com · Google-format retail catalog', 'xml',
                'RSS product catalog for brands using the Google Merchant Center format in impact.com.', $google,
                self::RETAIL, 'direct', ['xml'], 'google'),
            'sanoma' => Presets::preset('Sanoma · Feed-based Display Advertising', 'xml',
                'Google-format RSS for Sanoma display campaigns. Use HTTPS images and short banner copy.',
                self::RETAIL . ' sale_price product_type brand', self::PRICED, 'direct', ['xml'], 'sanoma'),
            'confect' => Presets::preset('Confect · Product Data Source', 'xml',
                'Retail assets for Confect catalog ad creative. Map a product image for every item.',
                $google . ' video_link', self::PRICED, 'direct', ['xml', 'csv'], 'google'),
            'text_ai' => Presets::preset('Text · AI Agent Product Directory', 'xml',
                'Google-format RSS for the Recommend products skill.', $google,
                self::RETAIL, 'direct', ['xml'], 'google'),
            'candid' => Presets::preset('Candid · Shoppable UGC', 'xml',
                'Google-format catalog for mapping shoppable media to stable product IDs.', $google . ' quantity',
                'id title link image_link', 'direct', ['xml', 'csv', 'tsv'], 'google'),
            'delta_projects' => Presets::preset('Delta Projects · Dynamic Ads', 'xml',
                'Basic Google-format RSS for Delta Projects feed-based creatives.',
                self::RETAIL . ' condition', self::RETAIL, 'direct', ['xml'], 'delta_projects'),
            'motive' => Presets::preset('Motive · Commerce Search', 'xml',
                'Merchant Center RSS for the Motive catalog wizard. Define the companion schema in Motive.', $google,
                self::RETAIL, 'direct', ['xml'], 'google'),
            'klaviyo' => Presets::preset('Klaviyo · Custom Product Catalog', 'xml',
                'Flat XML items for a custom Klaviyo catalog source and product recommendations.',
                self::PRODUCT . ' price quantity:inventory_quantity', self::PRODUCT, 'direct', ['xml'], 'klaviyo', 'flat'),
            'recombee' => Presets::preset('Recombee · Google Merchant Catalog', 'xml',
                'Google-format product catalog for the Recombee recommendation engine.', $google,
                self::RETAIL, 'direct', ['xml', 'csv', 'tsv'], 'google'),
            'smartsupp' => Presets::preset('Smartsupp · Mira AI Catalog', 'xml',
                'Google Merchant RSS for the Mira AI Shopping Assistant. Map a product type for every item.', $google,
                'id title description link price product_type', 'direct', ['xml'], 'google'),
            'suggestapi' => Presets::preset('SuggestAPI · Shopping Catalog Import', 'csv',
                'Google Shopping CSV for importing products into a search index.', $google,
                self::RETAIL, 'direct', ['csv'], 'google'),
            'pin_data_connect' => Presets::preset('Pin Data Connect · Store Catalog', 'xml',
                'Google-format RSS for the store product catalog connector.', $google,
                self::PRICED, 'direct', ['xml'], 'google'),
            'tanganica' => Presets::preset('Tanganica · Product Advertising', 'xml',
                'Google Shopping XML for the product feed used to build Tanganica campaigns.', $google,
                self::RETAIL, 'direct', ['xml'], 'google'),
        ];
    }

    public static function characterLimit(string $channel, string $field): ?int
    {
        $limits = match ($channel) {
            'snapchat' => ['id' => 128, 'title' => 375, 'description' => 5000],
            'x_shopping' => ['title' => 150, 'description' => 5000, 'color' => 100, 'size' => 100],
            'reddit' => ['id' => 128, 'title' => 300, 'description' => 5000],
            'moloco' => ['id' => 240, 'title' => 200, 'product_type' => 100],
            'sanoma' => ['id' => 50],
            'delta_projects' => ['id' => 255, 'title' => 2048, 'description' => 2048],
            default => [],
        };

        return $limits[$field] ?? null;
    }

    public static function availability(string $channel): ?array
    {
        return match ($channel) {
            'snapchat', 'x_shopping' => self::SOCIAL_STOCK,
            'reddit' => [...self::STOCK, 'preorder', 'backorder'],
            'adroll', 'moloco', 'sanoma', 'delta_projects' => self::STOCK,
            default => null,
        };
    }

    public static function usesSpacedAvailability(string $channel): bool
    {
        return in_array($channel, [
            'adroll', 'moloco', 'sanoma', 'delta_projects', 'cj_direct', 'synerise', 'polsat_media',
            'vk_ads', 'admitad', 'adflow', 'semly', 'sizely', 'goadserver', 'rakuten_advertising', 'ringier_axel_springer',
        ], true);
    }

    public static function requiresHttpsImage(string $channel): bool
    {
        return in_array($channel, ['klaviyo', 'moloco', 'sanoma'], true);
    }
}
