<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class PartnerPresets
{
    private const RETAIL_OFFER = 'id title description link image_link availability price';
    private const CATEGORIZED_OFFER = 'id title description link image_link price product_type';

    public static function all(): array
    {
        return [
            'awin' => self::handoff('Awin · Advertiser catalog handoff', 'csv',
                'Advertiser product IDs, deep links and merchant categories for the Awin column mapper.',
                'id:product_id title:product_name description link:deep_link image_link:image_url '
                . 'product_type:merchant_category price sale_price availability brand:brand_name gtin:product_GTIN mpn '
                . 'shipping_cost:delivery_cost shipping_time:delivery_time',
                self::CATEGORIZED_OFFER . ' availability', 'awin'),
            'impact' => self::handoff('impact.com · Retail catalog handoff', 'csv',
                'Retail offer content and source values for custom catalog mapping in impact.com.',
                'id:CatalogItemId title:Name description:Description link:Product_URL image_link:Image_URL '
                . 'availability:Stock_Availability price:Original_Price sale_price:Sale_Price brand:Manufacturer mpn:MPN gtin:GTIN '
                . 'product_type:Category item_group_id:Parent_SKU condition:Condition shipping_cost:Shipping_Rate',
                self::RETAIL_OFFER, 'impact'),
            'tradedoubler' => self::handoff('Tradedoubler · Product feed handoff', 'csv',
                'Stable advertiser product IDs, links, category and offer prices for a Tradedoubler feed.',
                'id:product_id title:name link:productURL image_link:imageURL price sale_price description '
                . 'product_type:category brand availability condition gtin shipping_cost shipping_time quantity',
                self::CATEGORIZED_OFFER, 'tradedoubler'),
            'daisycon' => self::handoff('Daisycon · General product feed handoff', 'csv',
                'General affiliate catalog data with product identity, delivery and stock inputs.',
                'id:sku title description link image_link:image price sale_price brand product_type:category '
                . 'gtin:ean mpn:model availability quantity:in_stock_amount condition '
                . 'lead_time:delivery_time shipping_cost:price_shipping',
                self::CATEGORIZED_OFFER, 'daisycon'),
            'cj' => self::handoff('CJ · Shopping product handoff', 'jsonl',
                'SKU and offer data for a CJ Shopping product import integration.',
                'id:sku title description link:buy_url image_link:image_url additional_image_link availability '
                . 'price:retail_price sale_price product_type:category brand gtin mpn condition',
                self::RETAIL_OFFER, 'cj'),
            'kelkoo' => self::handoff('Kelkoo Group · Shopping offer handoff', 'csv',
                'Merchant categories, product identifiers, current-stock inputs and home-delivery data.',
                'id title description link:product_url image_link:image_url mobile_link:mobile_url price sale_price '
                . 'availability quantity:stock_quantity product_type:merchant_category brand gtin mpn condition '
                . 'shipping_cost:delivery_cost shipping_time:delivery_time unit_price '
                . 'unit_pricing_measure:unit_price_measure unit_pricing_base_measure:unit_price_base_measure '
                . 'age_group color size gender item_group_id',
                self::RETAIL_OFFER . ' product_type shipping_cost', 'kelkoo'),
            'pricerunner' => self::handoff('PriceRunner · Retail offer handoff', 'tsv',
                'Gross price, delivery, stock, manufacturer identity and variant details for PriceRunner.',
                'id:sku title:name price shipping_cost availability:stock_status shipping_time:delivery_time '
                . 'brand:manufacturer gtin mpn link:url image_link:image_url product_type:category description '
                . 'condition sale_price sale_price_effective_date color size size_system item_group_id:group_id',
                self::RETAIL_OFFER . ' shipping_cost shipping_time brand gtin mpn product_type condition', 'pricerunner'),
            'geizhals' => self::handoff('Geizhals · EUR price-list handoff', 'tsv',
                'Gross EUR offers with manufacturer identity, order links and shipping inputs.',
                'id:sku title:name brand:manufacturer price sale_price link:deeplink availability '
                . 'shipping_cost shipping_time mpn gtin:ean unit_price product_type:category '
                . 'description image_link:image_url color size condition energy_efficiency_class',
                'id title brand price link', 'geizhals', 'EUR'),
            'billiger' => self::handoff('billiger.de · Offer handoff', 'csv',
                'Offer details and localized category source data for solute feed mapping.',
                'id:aid title:name brand description:desc link image_link:images additional_image_link price '
                . 'sale_price availability availability_date product_type:shop_cat shipping_cost shipping_time '
                . 'gtin mpn condition unit_price item_group_id color size energy_efficiency_class',
                self::RETAIL_OFFER . ' product_type', 'billiger', 'EUR'),
            'shopmania' => self::handoff('ShopMania · Offer handoff', 'csv',
                'Merchant codes, manufacturer identity and store categories for ShopMania.',
                'product_type:Category brand:Manufacturer mpn:MPN id:MPC title:Name description:Description '
                . 'link:Product_URL image_link:Image_URL price:Price sale_price shipping_cost:Shipping_Cost '
                . 'availability:Availability gtin:GTIN isbn:ISBN',
                'id title link image_link price product_type', 'shopmania'),
            'priceme' => self::handoff('PriceMe · New Zealand offer handoff', 'csv',
                'New Zealand offer prices, product categories and stock data for PriceMe onboarding.',
                'id:sku title:product_name product_type:category_name link:product_url price sale_price '
                . 'description image_link:image_url brand gtin mpn availability shipping_cost shipping_time',
                'id title link price product_type', 'priceme', 'NZD'),
        ];
    }

    private static function handoff(
        string $label,
        string $format,
        string $description,
        string $fields,
        string $required,
        string $family,
        string $currency = ''
    ): array {
        return Presets::preset($label, $format, $description, $fields, $required, 'starter', [], $family, 'flat', $currency);
    }
}
