<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class MarketFiles
{
    private const RETAIL = 'id title description link image_link availability price';
    private const COMPARISON = 'id title description link image_link price product_type';
    private const PRISJAKT = 'id title price link availability condition';

    public static function all(): array
    {
        return [
            'compari_ro' => Presets::preset('Compari.ro', 'xml',
                'Submit a Romanian comparison catalog with gross RON prices, manufacturer part numbers and the maximum delivery time in working days. An unavailable product uses NO.',
                'id:Identifier brand:Manufacturer title:Name product_type:Category link:ProductUrl mpn:ProductNumber '
                . 'price:Price lead_time:DeliveryTime description:Description image_link:ImageURL',
                'id brand title product_type link mpn price lead_time', 'direct', ['xml'], 'compari_ro', 'flat', 'RON'),
            'nabava' => Presets::preset('Nabava.net', 'xml',
                'Send the Croatian price list with VAT-inclusive EUR amounts. Match in_stock and out_of_stock to the store’s actual fulfillment options when setting up the import.',
                'title:name price link:url availability id:internal_product_id product_type:category image_link:image_url '
                . 'description brand shipping_cost gtin:ean',
                'id title price link availability', 'direct', ['xml'], 'nabava', 'flat', 'EUR'),
            'pricemania' => Presets::preset('Pricemania.sk', 'xml',
                'Use a stable Slovak catalog URL. Supply gross EUR, minimum shipping cost and dispatch days from 0 to 49, or 50 for details in store. Unavailable products use 100.',
                'id title:name description price product_type:category brand:manufacturer link:url image_link:picture '
                . 'mpn:part_number shipping_cost:shipping lead_time:availability gtin:ean',
                'id title description price product_type brand link image_link shipping_cost lead_time',
                'direct', ['xml'], 'pricemania', 'flat', 'EUR'),
            'prisjakt' => Presets::preset('Prisjakt / PriceSpy · Retail offers', 'csv',
                'Retail offers with the Prisjakt price, availability and condition fields.',
                self::PRISJAKT . ' description image_link additional_image_link brand gtin mpn product_type '
                . 'google_product_category sale_price sale_price_effective_date availability_date item_group_id color size',
                self::PRISJAKT, 'direct', ['csv', 'xml'], 'prisjakt', 'rss'),
            'zbozi' => Presets::preset('Zboží.cz · Czechia', 'xml',
                'Czech product comparison offers with VAT-inclusive CZK and dispatch lead time in whole days.',
                'id:ITEM_ID title:PRODUCTNAME description:DESCRIPTION link:URL price:PRICE_VAT image_link:IMGURL '
                . 'lead_time:DELIVERY_DATE additional_image_link:IMGURL_ALTERNATIVE brand:MANUFACTURER '
                . 'product_type:CATEGORYTEXT gtin:EAN mpn:PRODUCTNO isbn:ISBN item_group_id:ITEMGROUP_ID',
                'id title description link image_link price lead_time', 'direct', ['xml'], 'zbozi', 'zbozi', 'CZK'),
            'favi' => Presets::preset('FAVI · Retail product XML', 'xml',
                'Localized offers for FAVI with a detailed category, gross price and HTTPS product and image links.',
                self::RETAIL . ' product_type additional_image_link sale_price brand gtin item_group_id color',
                self::RETAIL . ' product_type', 'direct', ['xml'], 'favi', 'rss'),
            'guenstiger' => Presets::preset('guenstiger.de · Germany', 'csv',
                'German price comparison offers with gross EUR and merchant-supplied delivery details.',
                'id:order_number title:product_name brand:manufacturer gtin:ean mpn:mpn description '
                . 'price link:product_url image_link:image_url product_type:category shipping_time:delivery_time '
                . 'shipping_cost:ground_shipping energy_efficiency_class',
                'id title price link', 'direct', ['csv', 'tsv'], 'guenstiger', 'flat', 'EUR'),
            'arukereso' => self::handoff('Árukereső · Hungary offer handoff', 'csv',
                'Hungarian gross offers with manufacturer and lead time. Supply net prices for the final feed.',
                'id:Identifier brand:Manufacturer title:Name product_type:Category link:ProductUrl '
                . 'mpn:ProductNumber price:Price sale_price vat_rate image_link:ImageUrl description:Description '
                . 'gtin:EAN shipping_cost:DeliveryCost lead_time:DeliveryTime',
                'id brand title product_type link price', 'arukereso', 'HUF'),
            'pricecheck' => self::handoff('PriceCheck · South Africa offer handoff', 'csv',
                'ZAR comparison offers with SKU, category, images and stock for merchant onboarding.',
                'id:sku title:product_name description link:product_url image_link:image_url availability '
                . 'quantity:stock price sale_price product_type:category brand gtin mpn color size',
                self::RETAIL . ' product_type', 'pricecheck', 'ZAR'),
            'kieskeurig' => self::handoff('Kieskeurig.nl · Netherlands offer handoff', 'csv',
                'EAN, gross EUR, delivery charges and category for the Kieskeurig price feed.',
                'id:record_id product_type:productgroep brand:merk title:titel gtin:ean_code description:omschrijving '
                . 'price:prijs sale_price shipping_cost:verzendkosten link:deeplink image_link:afbeelding '
                . 'shipping_time:levertijd mpn:partnumber availability:voorraad',
                self::COMPARISON . ' brand gtin shipping_cost shipping_time', 'kieskeurig', 'EUR'),
            'vergelijk' => self::handoff('Vergelijk.nl · Compare Group offer handoff', 'csv',
                'Offer identity, product state, media and destination-specific shipping for Compare Group feed mapping.',
                'id:shopOfferId product_type:shopCategory link:deepLink title:productName '
                . 'description:productDescription brand gtin:identifierValue price:basePrice sale_price '
                . 'condition:productState image_link:mediaUrl availability:inStock quantity:nrInStock '
                . 'country:countryCode shipping_time:deliveryTime shipping_cost:deliveryPrice item_group_id:variantGroup',
                self::COMPARISON . ' brand gtin condition availability country shipping_time shipping_cost', 'vergelijk', 'EUR'),
            'jeftinije' => self::handoff('Jeftinije / Ceneje · Offer handoff', 'csv',
                'Offers for the CNJExport layout with category, related images, current stock and delivery inputs.',
                'id:ID title:name description link image_link:mainImage additional_image_link:moreImages '
                . 'price sale_price availability:stock product_type:fileUnder category_id:cenCategoryId '
                . 'brand gtin:EAN shipping_cost:deliveryCost lead_time:deliveryTimeMin',
                self::RETAIL . ' product_type', 'jeftinije', 'EUR'),
            'glami' => Presets::preset('GLAMI · Available fashion variants', 'xml',
                'In-stock fashion offers with a localized category, nested size and color parameters and gross price. Map delivery date to zero.',
                'id:ITEM_ID item_group_id:ITEMGROUP_ID title:PRODUCTNAME description:DESCRIPTION link:URL '
                . 'image_link:IMGURL additional_image_link:IMGURL_ALTERNATIVE price:PRICE_VAT brand:MANUFACTURER '
                . 'product_type:CATEGORYTEXT size size_system color:colour lead_time:DELIVERY_DATE',
                self::COMPARISON . ' brand size lead_time', 'direct', ['xml'], 'glami', 'glami'),
            'walmart' => self::handoff('Walmart Marketplace · Ship-node inventory handoff', 'jsonl',
                'SKU and stock counted at a Walmart ship node for the multi-node inventory feed.',
                'id:sku warehouse_id:shipNode quantity:amount',
                'id warehouse_id quantity', 'walmart'),
            'newegg' => self::handoff('Newegg Business / Canada · Price and inventory handoff', 'jsonl',
                'Seller part number, pricing and warehouse quantity for the inventory and price envelope.',
                'id:SellerPartNumber price:SellingPrice sale_price quantity:Inventory fulfillment_type:FulfillmentOption',
                'id price quantity', 'newegg'),
            'cdiscount' => self::handoff('Cdiscount / Octopia · Offer update handoff', 'jsonl',
                'Existing seller offer reference, gross price and stock for an Octopia update package.',
                'id:sellerExternalReference price sale_price quantity marketplace_id:salesChannelId',
                'id price quantity marketplace_id', 'cdiscount', 'EUR'),
            'otto' => self::handoff('OTTO Market · Availability handoff', 'jsonl',
                'Sellable inventory by partner SKU for OTTO Market availability updates.',
                'id:sku quantity',
                'id quantity', 'otto'),
            'flipkart' => self::handoff('Flipkart · Location inventory handoff', 'jsonl',
                'Seller SKU, Flipkart product ID and stock counted at a selling location.',
                'id:sku marketplace_id:product_id warehouse_id:location_id quantity:inventory',
                'id marketplace_id warehouse_id quantity', 'flipkart'),
            'emag' => self::handoff('eMAG Marketplace · Offer handoff', 'jsonl',
                'Seller product reference, price inputs and warehouse stock for an eMAG offer integration.',
                'id:part_number gtin:ean title:name category_id:category_id brand price:regular_price_source '
                . 'sale_price:sale_price_source vat_rate quantity:stock warehouse_id lead_time:handling_time',
                'id price quantity', 'emag'),
            'trendyol' => self::handoff('Trendyol · Stock and price handoff', 'jsonl',
                'Existing offer barcode with list price, sale price and quantity.',
                'id:sku gtin:barcode price:listPrice sale_price:salePrice quantity',
                'id gtin price quantity', 'trendyol'),
            'etsy' => self::handoff('Etsy · Draft listing handoff', 'jsonl',
                'Listing copy, stock and taxonomy for an Etsy draft listing integration.',
                'id:sku title description price sale_price quantity category_id:taxonomy_id '
                . 'image_link:image_url additional_image_link material item_group_id',
                'id title description price quantity category_id image_link', 'etsy'),
            'mercado_libre' => self::handoff('Mercado Libre · Listing handoff', 'jsonl',
                'Seller SKU, localized listing copy, category and offer values for a Mercado Libre account.',
                'id:seller_sku title description category_id price sale_price quantity:available_quantity '
                . 'condition marketplace_id:site_id image_link:picture_url additional_image_link gtin brand',
                'id title category_id price quantity condition marketplace_id image_link', 'mercado_libre'),
            'lazada' => self::handoff('Lazada · Product and SKU handoff', 'jsonl',
                'Product content, seller SKU and selling price inputs for a Lazada regional catalog.',
                'id:SellerSku category_id:PrimaryCategory title:name description brand mpn:model price '
                . 'sale_price:special_price quantity image_link:image_url additional_image_link item_group_id',
                'id category_id title description price quantity image_link', 'lazada'),
            'rakuten_fr' => self::handoff('Rakuten France · Stock import handoff', 'csv',
                'Seller SKU, barcode, item condition and selling price for the Rakuten France import template.',
                'id:sku gtin:barcode condition:quality price:selling_price sale_price quantity '
                . 'image_link:image_url title brand product_type:product_type',
                'id gtin condition price quantity image_link', 'rakuten_fr', 'EUR'),
            'yahoo_japan' => self::handoff('Yahoo! Shopping Japan · Product CSV handoff', 'csv',
                'Store category path, item code and JPY pricing for the Yahoo! Shopping upload template.',
                'product_type:path title:name id:code price sale_price:sale-price category_id:product-category '
                . 'description:caption gtin:jan image_link:item-image-urls',
                'id title price category_id product_type', 'yahoo_japan', 'JPY'),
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
