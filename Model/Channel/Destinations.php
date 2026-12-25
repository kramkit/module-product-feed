<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

/** One receiving service can have several country, inventory and assortment layouts. */
final class Destinations
{
    public const COMMERCE = ['comparison', 'marketplace', 'shopping', 'advertising', 'affiliate', 'social_commerce'];

    private const REFERENCES = [
        'google' => ['shopping', 'https://support.google.com/merchants/answer/7052112?hl=en'],
        'meta' => ['advertising', 'https://www.facebook.com/business/tools/shops/catalog-data?locale=en_GB'],
        'microsoft' => ['shopping', 'https://help.ads.microsoft.com/apex/index/3/en-us/51084'],
        'tiktok' => ['advertising', 'https://ads.tiktok.com/resources/help/article/catalog-product-parameters'],
        'pinterest' => ['social_commerce', 'https://help.pinterest.com/en/business/article/before-you-get-started-with-catalogs'],
        'chatgpt' => ['shopping', 'https://developers.openai.com/commerce/specs/file-upload/products?fields=required&version=currently-stable&view=table'],
        'idealo' => ['comparison', 'https://idealo.github.io/csv-importer/de/csv/'],
        'heureka' => ['comparison', 'https://sluzby.heureka.cz/help/xml-feed/'],
        'skroutz' => ['marketplace', 'https://developer.skroutz.gr/products/xml_feed/'],
        'snapchat' => ['advertising', 'https://businesshelp.snapchat.com/s/article/product-catalog-specs?language=en_GB'],
        'reddit' => ['advertising', 'https://business.reddithelp.com/articles/Knowledge/catalog-requirements'],
        'x_shopping' => ['advertising', 'https://help.x.com/en/business-and-advertising/shopping-specs'],
        'criteo' => ['advertising', 'https://help.criteo.com/kb/guide/en/set-up-your-product-catalog-x21HrwcuTy/Steps/775589'],
        'adroll' => ['advertising', 'https://help.adroll.com/hc/en-us/articles/37457052225805-Connect-your-Product-Feed-to-AdRoll'],
        'moloco' => ['advertising', 'https://help.moloco.com/hc/en-us/articles/1500004299001-Integrate-product-feed-to-Dynamic-Product-Ad-DPA'],
        'impact' => ['affiliate', 'https://help.impact.com/brand/what-would-you-like-to-learn-about/platform-features/product-catalogs/file-formats-for-product-catalogs'],
        'sanoma' => ['advertising', 'https://media.sanoma.fi/en/tools-mediaplanning/material-instructions/digital-material-instructions/feed-based-advertising'],
        'delta_projects' => ['advertising', 'https://docs.deltaprojects.com/html5/feeds/feed_xml.html'],
        'tanganica' => ['advertising', 'https://help.tanganica.com/en/articles/12473453-general-instructions'],
        'pin_data_connect' => ['social_commerce', 'https://pindataconnect.com/help/connect-a-product-feed'],
        'confect' => ['creative', 'https://academy.confect.io/articles/data-source-integrations/data-source-requirements'],
        'text_ai' => ['assistant', 'https://www.text.com/help/connect-product-catalog/'],
        'candid' => ['social_commerce', 'https://support.getcandid.com/support/solutions/articles/5000015105-product-feeds-connecting-your-e-commerce-catalog'],
        'motive' => ['search', 'https://docs.motive.co/installing-motive/feed-schema-reference.html'],
        'klaviyo' => ['retention', 'https://developers.klaviyo.com/en/docs/guide_to_syncing_a_custom_catalog_feed_to_klaviyo'],
        'recombee' => ['recommendations', 'https://docs.recombee.com/catalog_feeds/google-merchant-feed'],
        'smartsupp' => ['assistant', 'https://help.smartsupp.com/en/articles/12647651-how-to-export-product-feeds-from-various-e-commerce-platforms-for-miraai-shopping-assistant'],
        'suggestapi' => ['search', 'https://www.suggestapi.com/docs/console/import-a-catalog/'],
        'compari_ro' => ['comparison', 'https://www.compari.ro/static/feed-requirements.html'],
        'nabava' => ['comparison', 'https://www.nabava.net/clanci/blog/specifikacija-cjenika-2869t6'],
        'pricemania' => ['comparison', 'https://www.pricemania.sk/specifikacia-xml-feedu/'],
        'prisjakt' => ['comparison', 'https://developer.prisjakt.nu/docs/sections/for-shops/offer-inventory/feeds/offer/formats/'],
        'zbozi' => ['comparison', 'https://napoveda.sklik.cz/reklamy/xml-feed/specifikace/'],
        'favi' => ['shopping', 'https://help.favionline.com/en/basic-information-xml'],
        'guenstiger' => ['comparison', 'https://static.guenstiger.de/download/ProductFileInstructionsguenstiger.pdf'],
        'glami' => ['shopping', 'https://help.glami.info/xml-feed/xml-feed-mandatory-parameters'],
    ];

    private const REQUIRED = 'id title description price availability condition brand link image_link';
    private const COLUMNS = 'id title description link image_link availability condition price sale_price brand gtin mpn '
        . 'item_group_id color size material pattern gender age_group google_product_category product_type '
        . 'additional_image_link sale_price_effective_date custom_label_0 custom_label_1 custom_label_2 custom_label_3 custom_label_4';

    public static function kinds(): array
    {
        return [
            'shopping' => __('Shopping and product discovery'),
            'comparison' => __('Price comparison'),
            'marketplace' => __('Marketplaces'),
            'advertising' => __('Advertising'),
            'affiliate' => __('Affiliate networks'),
            'social_commerce' => __('Social commerce'),
            'creative' => __('Creative tools'),
            'reviews' => __('Product reviews'),
            'search' => __('Store search'),
            'recommendations' => __('Recommendations'),
            'assistant' => __('Shopping assistants'),
            'retention' => __('Email and customer engagement'),
            'pricing' => __('Price monitoring'),
            'analytics' => __('Catalog analytics'),
            'catalog' => __('Catalog management'),
        ];
    }

    /** Add documentation to pre-existing templates without changing their wire format. */
    public static function annotate(array $catalog): array
    {
        foreach ($catalog as $key => $preset) {
            if ($preset['support'] !== 'direct' || isset($preset['source'])) {
                continue;
            }
            $destination = Library::destination($key, $preset);
            [$kind, $source] = self::REFERENCES[$destination];
            $catalog[$key]['kind'] = $kind;
            $catalog[$key]['source'] = match ($key) {
                'heureka_sk' => 'https://sluzby.heureka.sk/help/xml-file-specification/',
                'google_local_inventory' => 'https://support.google.com/merchants/answer/14819809?hl=en',
                'google_regional_inventory' => 'https://support.google.com/merchants/answer/16786149?hl=en',
                default => isset($preset['supplemental']) || $key === 'google_labels'
                    ? 'https://support.google.com/merchants/answer/14990942?hl=en' : $source,
            };
        }
        return $catalog;
    }

    public static function all(): array
    {
        $result = [];
        $groups = [
            ShoppingDestinations::all(), RegionalDestinations::all(), DistributionDestinations::all(), RetailDestinations::all(),
            AdvertisingDestinations::all(), DiscoveryDestinations::all(), EngagementDestinations::all(),
        ];
        foreach ($groups as $group) {
            foreach ($group as $key => $contract) {
                if (isset($result[$key])) {
                    throw new \LogicException('Duplicate destination key ' . $key);
                }
                $result[$key] = self::preset($key, $contract);
            }
        }
        return $result;
    }

    private static function preset(string $key, array $contract): array
    {
        [$family, $format] = match ($contract['schema']) {
            'google_xml' => ['google', 'xml'],
            'google_tsv' => ['google', 'tsv'],
            'meta_xml' => ['meta', 'xml'],
            'meta_csv' => ['meta', 'csv'],
            'easy_xml' => ['easyplatform', 'xml'],
            'axon_csv' => ['applovin', 'csv'],
            default => throw new \LogicException('Unknown destination layout for ' . $key),
        };
        $fields = self::COLUMNS;
        $required = self::REQUIRED;
        if ($family === 'google') {
            $fields .= ' availability_date identifier_exists';
        } elseif ($family === 'applovin') {
            $fields = 'id item_group_id:itemId title:name availability:isAvailable price sale_price:salePrice '
                . 'image_link:primaryImageUrl link:webUrl sale_price_effective_date:salePriceStartDate';
            $required = 'id item_group_id title availability price image_link link';
        } elseif ($family === 'easyplatform') {
            $fields = 'id link title description image_link price sale_price brand availability condition gtin';
            $required = 'id title link image_link price availability';
        }
        if ($key === 'sizely') {
            $fields .= ' product_width product_length product_height';
            $required .= ' product_width product_length';
        }
        if (isset($contract['shipping'])) {
            $fields .= ' shipping_cost:shipping';
            $required .= ' shipping_cost';
        }
        if (isset($contract['require'])) {
            $required .= ' ' . $contract['require'];
        }
        $required = implode(' ', array_unique(explode(' ', $required)));
        $preset = Presets::preset(
            $contract['name'], $format, $contract['setup'], $fields, $required, 'direct', [$format],
            $family, $format === 'xml' ? 'rss' : 'flat', $contract['currency'] ?? ''
        );
        if (array_diff($preset['required'], array_keys($preset['fields']))) {
            throw new \LogicException('Missing destination fields for ' . $key);
        }
        return $preset + [
            'destination' => $contract['destination'] ?? $key,
            'source' => $contract['source'], 'kind' => $contract['kind'],
            'schema' => $contract['schema'], 'rules' => array_intersect_key($contract, array_flip([
                'shipping', 'stock', 'condition', 'identity', 'https', 'availability',
            ])),
        ];
    }
}
