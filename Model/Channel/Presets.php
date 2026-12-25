<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

use InvalidArgumentException;

final class Presets
{
    private const BASIC = 'id title description link image_link availability price';
    private const LABELS = 'custom_label_0 custom_label_1 custom_label_2 custom_label_3 custom_label_4';
    private const APPAREL = 'color size gender age_group';
    private const GOOGLE_EXTRAS = 'additional_image_link mobile_link availability_date sale_price_effective_date '
        . 'identifier_exists adult multipack is_bundle unit_pricing_measure unit_pricing_base_measure shipping_weight '
        . 'size_system size_type energy_efficiency_class certification promotion_id product_highlight lifestyle_image_link expiration_date';
    private const META_EXTRAS = 'additional_image_link sale_price_effective_date';
    private const SKROUTZ_FIELDS = 'id:uid title:name link:url image_link:image additional_image_link:additional_imageurl '
        . 'product_type:category price:price_with_vat vat_rate:vat shipping_time:availability brand:manufacturer '
        . 'mpn:mpn gtin:ean description:description quantity:quantity shipping_cost:shipping_cost color:color '
        . 'size:size country_of_origin:country_of_origin expiration_date:expiration_date';
    private const SKROUTZ_REQUIRED = 'id title description link image_link product_type price vat_rate shipping_time brand mpn gtin quantity';
    private const HEUREKA_FIELDS = 'id:ITEM_ID title:PRODUCTNAME description:DESCRIPTION link:URL image_link:IMGURL '
        . 'additional_image_link:IMGURL_ALTERNATIVE price:PRICE_VAT vat_rate:VAT brand:MANUFACTURER '
        . 'product_type:CATEGORYTEXT gtin:EAN isbn:ISBN lead_time:DELIVERY_DATE item_group_id:ITEMGROUP_ID';
    private const IDEALO_FIELDS = 'id:sku brand title product_type:categoryPath link:url gtin:eans description '
        . 'price shipping_cost:deliveryCosts_dhl shipping_time:delivery image_link:imageUrl mpn:han '
        . 'color:colour size gender condition:condition multipack:packagingUnit';
    private const CENEO_FIELDS = 'id link:url price lead_time:avail quantity:stock title:name product_type:cat '
        . 'image_link:main additional_image_link:i description:desc brand:Marka gtin:EAN mpn:Kod_producenta isbn:ISBN';

    public static function formats(): array
    {
        return [
            'xml' => 'XML',
            'csv' => 'CSV',
            'tsv' => 'TSV',
            'json' => 'JSON',
            'jsonl' => 'JSON Lines',
        ];
    }

    private const MEASUREMENTS = [
        'product_length', 'product_width', 'product_height', 'product_weight',
        'shipping_length', 'shipping_width', 'shipping_height', 'shipping_label', 'return_policy_label',
        'min_handling_time', 'max_handling_time', 'cost_of_goods_sold',
    ];

    public static function measurementFields(): array
    {
        return self::MEASUREMENTS;
    }

    public static function extraFields(): array
    {
        return array_merge(self::MEASUREMENTS, explode(' ', 'additional_image_link mobile_link availability_date sale_price_effective_date '
            . 'identifier_exists adult multipack is_bundle unit_pricing_measure unit_pricing_base_measure shipping_weight '
            . 'shipping_cost shipping_time quantity category_id marketplace_id fulfillment_type lead_time vat_rate '
            . 'country_of_origin size_system size_type energy_efficiency_class certification promotion_id product_highlight '
            . 'lifestyle_image_link expiration_date store_code region_id pickup_method pickup_sla isbn unit_price video_link '
            . 'variant_names variant_values delivery_code dispatch_time warehouse_id condition_code language bullet_point policy_id '
            . 'country collection_code seller_name target_countries'));
    }

    public static function googleFields(): string
    {
        return implode(' ', Fields::ORDER) . ' ' . self::GOOGLE_EXTRAS;
    }

    public static function metaFields(): string
    {
        return implode(' ', Fields::ORDER) . ' ' . self::META_EXTRAS;
    }

    public static function all(): array
    {
        static $presets;
        if (isset($presets)) {
            return $presets;
        }

        $common = implode(' ', Fields::ORDER);
        $google = self::googleFields();
        $meta = self::metaFields();
        $custom = $common . ' ' . implode(' ', array_diff(self::extraFields(), self::MEASUREMENTS, ['seller_name', 'target_countries']));
        $identity = 'id title brand gtin mpn isbn category_id product_type';
        $offer = 'id:sku gtin condition price sale_price quantity';
        $direct = 'direct';
        $starter = 'starter';

        $core = [
            'google' => self::preset('Google Shopping', 'xml', 'Primary Merchant Center product data.', $google),
            'google_apparel' => self::preset('Google Shopping · Apparel', 'xml',
                'Clothing and footwear with checks for size, color, age group and gender.', $google,
                self::BASIC . ' ' . self::APPAREL, $direct, ['xml', 'tsv'], 'google'),
            'google_unit_pricing' => self::preset('Google Shopping · Unit pricing', 'xml',
                'Products that need price per measure, including both measure and base measure.', $google,
                self::BASIC . ' unit_pricing_measure unit_pricing_base_measure', $direct, ['xml', 'tsv'], 'google'),
            'google_certification' => self::preset('Google Shopping · EU certification', 'xml',
                'Regulated products that use a mapped certification, such as an EPREL registration.', $google,
                self::BASIC . ' certification', $direct, ['xml', 'tsv'], 'google'),
            'google_labels' => self::preset('Google Shopping · Supplemental labels', 'tsv',
                'Campaign labels keyed to existing primary offers.', 'id ' . self::LABELS, 'id', $direct, ['tsv'], 'google'),
            'google_local_inventory' => self::preset('Google Shopping · Local inventory', 'tsv',
                'One location per profile. Map actual local stock and the Merchant Center store code.',
                'id store_code availability quantity price sale_price sale_price_effective_date pickup_method pickup_sla',
                'id store_code availability', $direct, ['xml', 'tsv'], 'google'),
            'google_regional_inventory' => self::preset('Google Shopping · Regional inventory', 'xml',
                'Regional price and availability overrides keyed to the main source and a configured region.',
                'id region_id availability price sale_price sale_price_effective_date', 'id region_id',
                $direct, ['xml', 'tsv'], 'google'),
            'meta' => self::preset('Meta Catalog', 'csv', 'Retail product data for Meta Commerce Manager.', $meta,
                self::BASIC . ' condition', $direct, ['csv', 'tsv', 'xml'], 'meta'),
            'meta_apparel' => self::preset('Meta Catalog · Apparel', 'csv',
                'Retail apparel with variant attributes mapped before publication.', $meta,
                self::BASIC . ' condition color size', $direct, ['csv', 'tsv', 'xml'], 'meta'),
            'meta_localization' => self::preset('Meta Catalog · Localization handoff', 'csv',
                'Existing content IDs with translated copy, links and market data for account-specific overrides.',
                'id title description link image_link price sale_price availability country language', 'id title description',
                $starter, [], 'meta', 'flat'),
            'microsoft' => self::preset('Microsoft Shopping', 'tsv',
                'Microsoft Merchant Center product attributes with a tab-separated data source.',
                $common . ' additional_image_link sale_price_effective_date shipping_weight mobile_link identifier_exists',
                self::BASIC, $direct, ['tsv'], 'microsoft'),
            'microsoft_apparel' => self::preset('Microsoft Shopping · Apparel', 'tsv',
                'Microsoft Shopping apparel with mapped size, color, age group and gender.',
                $common . ' additional_image_link sale_price_effective_date shipping_weight mobile_link identifier_exists',
                self::BASIC . ' ' . self::APPAREL, $direct, ['tsv'], 'microsoft'),
            'tiktok' => self::preset('TikTok Catalog', 'csv',
                'TikTok Ads Manager catalog with SKU, pricing, availability and creative assets.',
                'id:sku_id title description availability condition price link image_link brand google_product_category '
                . 'video_link additional_image_link age_group color gender item_group_id material pattern product_type '
                . 'sale_price sale_price_effective_date shipping_weight gtin mpn size ' . self::LABELS,
                self::BASIC . ' condition brand', $direct, ['csv'], 'tiktok'),
            'tiktok_video' => self::preset('TikTok Catalog · Product video', 'csv',
                'The product catalog with a mapped video link for video placement.',
                'id:sku_id title description availability condition price link image_link brand video_link '
                . 'additional_image_link sale_price sale_price_effective_date item_group_id ' . self::LABELS,
                self::BASIC . ' condition brand video_link', $direct, ['csv'], 'tiktok'),
            'pinterest' => self::preset('Pinterest Retail', 'csv',
                'Retail catalog data for Product Pins, with optional variant names and values.',
                $common . ' additional_image_link sale_price_effective_date variant_names variant_values',
                self::BASIC, $direct, ['xml', 'csv', 'tsv'], 'pinterest'),
            'pinterest_country' => self::preset('Pinterest · Supplemental country handoff', 'csv',
                'Country-specific prices and availability for existing Product Pins.',
                'id country price sale_price availability link', 'id country price availability', $starter, [], 'pinterest', 'flat'),
            'pinterest_language' => self::preset('Pinterest · Supplemental language handoff', 'csv',
                'Language-specific copy for existing Product Pins.',
                'id language title description link', 'id language title description', $starter, [], 'pinterest', 'flat'),
            'chatgpt' => self::preset('ChatGPT · Product discovery', 'jsonl',
                'Stable file upload for discovery. Map a seller name and target countries such as US. Use the default JSON Lines layout.',
                'id:item_id title description link:url brand seller_name image_link:image_url availability price target_countries '
                . 'item_group_id:group_id color size material gender age_group additional_image_link:additional_image_urls '
                . 'gtin mpn sale_price product_type:product_category',
                'id title description link brand seller_name image_link availability price target_countries',
                $direct, ['jsonl'], 'chatgpt', 'flat'),
            'amazon' => self::preset('Amazon · Listing content handoff', 'jsonl',
                'SKU, taxonomy and product content for Product Type Definitions mapping.',
                'id:sku title description bullet_point brand gtin mpn category_id:product_type image_link additional_image_link marketplace_id',
                'id title description category_id marketplace_id', $starter, [], 'amazon', 'flat'),
            'amazon_offer' => self::preset('Amazon · Merchant-fulfilled offer handoff', 'jsonl',
                'Offer prices and merchant-managed stock for a listings integration.',
                $offer . ' fulfillment_type lead_time marketplace_id', 'id price quantity marketplace_id',
                $starter, [], 'amazon', 'flat'),
            'amazon_fba' => self::preset('Amazon · FBA offer handoff', 'jsonl',
                'Fulfilled-by-Amazon pricing information and fulfillment channel. Map stock in your FBA workflow.',
                'id:sku gtin condition price sale_price fulfillment_type marketplace_id',
                'id price fulfillment_type marketplace_id', $starter, [], 'amazon', 'flat'),
            'ebay' => self::preset('eBay · Listing handoff', 'jsonl',
                'Inventory item content for an eBay listings integration with category and condition IDs.',
                'id:sku title description image_link additional_image_link brand gtin mpn category_id condition_code '
                . 'item_group_id color size marketplace_id', 'id title description image_link category_id condition_code marketplace_id',
                $starter, [], 'ebay', 'flat'),
            'ebay_inventory' => self::preset('eBay · Price and quantity handoff', 'jsonl',
                'Merchant stock and offer pricing for an existing eBay listing integration.',
                'id:sku price quantity warehouse_id marketplace_id', 'id price quantity marketplace_id',
                $starter, [], 'ebay', 'flat'),
            'idealo' => self::preset('idealo · Germany', 'csv',
                'VAT-inclusive EUR offers with delivery time and a DHL shipping column.',
                self::IDEALO_FIELDS, 'id title link price shipping_time shipping_cost', $direct, ['csv'], 'idealo', 'flat', 'EUR'),
            'idealo_unit_pricing' => self::preset('idealo · Germany unit pricing', 'csv',
                'Germany offers with a merchant-supplied unit price for products subject to base-price labelling.',
                self::IDEALO_FIELDS . ' unit_price:basePrice', 'id title link price shipping_time shipping_cost unit_price',
                $direct, ['csv'], 'idealo', 'flat', 'EUR'),
            'ceneo' => self::preset('Ceneo · Poland', 'xml',
                'Polish price-comparison offers with mapped lead code and category. Confirm the account contract.',
                self::CENEO_FIELDS, 'id title description link price product_type image_link lead_time', $starter, [], 'ceneo', 'ceneo', 'PLN'),
            'ceneo_books' => self::preset('Ceneo · Poland books', 'xml',
                'Polish book offers with an ISBN and a mapped category.',
                self::CENEO_FIELDS, 'id title description link price product_type image_link lead_time isbn',
                $starter, [], 'ceneo', 'ceneo', 'PLN'),
            'heureka' => self::preset('Heureka · Czechia', 'xml',
                'Basic XML with Czech taxonomy, VAT-inclusive CZK and a mapped delivery lead time.',
                self::HEUREKA_FIELDS, 'id title description link image_link price product_type lead_time',
                $direct, ['xml'], 'heureka', 'heureka', 'CZK'),
            'heureka_sk' => self::preset('Heureka · Slovakia', 'xml',
                'Basic XML with Slovak taxonomy, VAT-inclusive EUR and a mapped delivery lead time.',
                self::HEUREKA_FIELDS, 'id title description link image_link price product_type lead_time',
                $direct, ['xml'], 'heureka', 'heureka', 'EUR'),
            'heureka_books' => self::preset('Heureka · Czechia books', 'xml',
                'Czech book offers with both EAN and ISBN fields.',
                self::HEUREKA_FIELDS, 'id title description link image_link price product_type lead_time gtin isbn',
                $direct, ['xml'], 'heureka', 'heureka', 'CZK'),
            'bol' => self::preset('bol.com · Offer handoff', 'jsonl',
                'EAN, condition, price, quantity and delivery for the retailer offer workflow.',
                $offer . ' fulfillment_type delivery_code', 'id gtin condition price quantity fulfillment_type delivery_code',
                $starter, [], 'bol', 'flat', 'EUR'),
            'bol_content' => self::preset('bol.com · Product content handoff', 'jsonl',
                'EAN, localized content, classification and assets for a product content integration.',
                'id:sku gtin title description brand image_link additional_image_link category_id language color size',
                'id gtin title description image_link category_id language', $starter, [], 'bol', 'flat'),
            'kaufland' => self::preset('Kaufland · Inventory handoff', 'csv',
                'Leaf fields for stock and offer integration. Review storefront and replacement semantics before import.',
                'id:id_offer gtin:ean condition price quantity:amount lead_time:handling_time warehouse_id delivery_code',
                'id gtin condition price quantity lead_time', $starter, [], 'kaufland', 'flat'),
            'kaufland_content' => self::preset('Kaufland · Product content handoff', 'csv',
                'Data for category-specific product registration and localized attribute mapping.',
                'id:sku gtin:ean title description image_link additional_image_link brand category_id language '
                . 'mpn:manufacturer_part_number',
                'id gtin title description image_link category_id language', $starter, [], 'kaufland', 'flat'),
            'allegro' => self::preset('Allegro · Offer handoff', 'jsonl',
                'Linked product, stock and pricing input for building a product-offers API request.',
                $offer . ' marketplace_id delivery_code', 'id gtin price quantity marketplace_id delivery_code',
                $starter, [], 'allegro', 'flat'),
            'allegro_content' => self::preset('Allegro · Product content handoff', 'jsonl',
                'Product set source fields for category parameters, offer copy and images.',
                'id:sku title description image_link additional_image_link gtin brand mpn category_id condition_code marketplace_id',
                'id title description image_link category_id marketplace_id', $starter, [], 'allegro', 'flat'),
            'skroutz' => self::preset('Skroutz · Greece', 'xml',
                'Base product XML including current price, VAT, delivery estimate and counted stock.',
                self::SKROUTZ_FIELDS, self::SKROUTZ_REQUIRED,
                $direct, ['xml'], 'skroutz', 'skroutz', 'EUR'),
            'skroutz_apparel' => self::preset('Skroutz · Apparel handoff', 'xml',
                'Variant rows with size, color and additional images for building nested Skroutz variations.',
                self::SKROUTZ_FIELDS . ' item_group_id:group_id',
                self::SKROUTZ_REQUIRED . ' additional_image_link size color item_group_id',
                $starter, [], 'skroutz', 'skroutz', 'EUR'),
            'custom' => self::preset('Custom partner · Catalog', 'jsonl',
                'Full catalog export with a selectable layout and merchant-defined labels.',
                $custom, 'id', 'custom', [], 'custom', 'flat'),
            'custom_inventory' => self::preset('Custom partner · Inventory', 'jsonl',
                'Stock and prices for an internal or partner import.',
                'id:sku availability price sale_price quantity warehouse_id lead_time', 'id availability price',
                'custom', [], 'custom', 'flat'),
            'custom_identity' => self::preset('Custom partner · Product identity', 'csv',
                'Identifiers and taxonomy for catalog enrichment or deduplication.',
                $identity, 'id title', 'custom', [], 'custom', 'flat'),
            'custom_content' => self::preset('Custom partner · Product content', 'json',
                'Merchant content, product images and locale for a downstream catalog.',
                'id:sku title description image_link additional_image_link language brand product_type color size',
                'id title description', 'custom', [], 'custom', 'flat'),
        ];
        foreach ([
            'amazon' => ['Amazon', 'USD', 'warehouse_id'],
            'ebay' => ['eBay', '', 'marketplace_id'],
            'walmart' => ['Walmart', 'USD', 'warehouse_id'],
            'allegro' => ['Allegro', '', 'marketplace_id'],
            'kaufland' => ['Kaufland', '', 'marketplace_id'],
        ] as $market => [$label, $currency, $target]) {
            $core[$market . '_listing'] = self::preset(
                $label . ' · Create a listing', 'jsonl',
                'Prepare new seller listings. Check the assigned stock, product identifiers, images and category facts. '
                . 'Approve the local snapshot and review each seller command before submission.',
                'id title description image_link condition price sale_price quantity availability link additional_image_link '
                . 'gtin brand mpn bullet_point category_id condition_code product_type item_group_id color size material '
                . 'pattern gender age_group warehouse_id delivery_code language lead_time',
                'id title description image_link condition price quantity availability'
                . (in_array($market, ['kaufland', 'allegro', 'walmart'], true) ? ' gtin' : ''),
                'api', [], $market . '_listing', 'flat', $currency
            ) + ['destination' => $market, 'kind' => 'marketplace', 'purpose' => 'listing'];
            $core[$market . '_sync'] = self::preset(
                $label . ' · Price and stock API', 'jsonl',
                'Prepare absolute price and quantity updates for existing offers. '
                . ($target === 'marketplace_id' ? 'Map marketplace_id to the remote offer or unit ID.' : 'Check the fulfillment location.')
                . ' Review the local JSON Lines snapshot before enabling the server connection.',
                'id price sale_price quantity availability ' . $target,
                'id price quantity availability' . ($target === 'marketplace_id' ? ' marketplace_id' : ''),
                'api', [], $market . '_sync', 'flat', $currency
            ) + ['destination' => $market, 'kind' => 'marketplace'];
        }
        $catalog = $core;
        foreach ([PartnerPresets::all(), Programs::all($core), RetailFiles::all(), MarketFiles::all(), Destinations::all()] as $group) {
            if (array_intersect_key($catalog, $group)) {
                throw new \LogicException('Duplicate product feed preset key.');
            }
            $catalog += $group;
        }
        return $presets = Destinations::annotate($catalog);
    }

    public static function get(string $channel): array
    {
        return self::all()[$channel] ?? throw new InvalidArgumentException((string)__('Select a supported feed channel.'));
    }

    public static function layout(string $channel, string $format, string $layout): string
    {
        return Layout::normalize($channel, $format, $layout);
    }

    public static function preset(
        string $label,
        string $format,
        string $description,
        string $fields,
        string $required = self::BASIC,
        string $support = 'direct',
        array $directFormats = ['xml', 'tsv'],
        string $family = 'google',
        string $xml = 'rss',
        string $currency = ''
    ): array {
        $columns = [];
        foreach (explode(' ', $fields) as $pair) {
            [$field, $column] = array_pad(explode(':', $pair, 2), 2, null);
            $columns[$field] = $column ?? $field;
        }

        return [
            'label' => $label,
            'format' => $format,
            'description' => $description,
            'formats' => $family === 'chatgpt' ? ['jsonl'] : array_keys(self::formats()),
            'support' => $support,
            'direct_formats' => $directFormats,
            'fields' => $columns,
            'required' => explode(' ', $required),
            'family' => $family,
            'xml' => $xml,
            'currency' => $currency,
        ];
    }
}
