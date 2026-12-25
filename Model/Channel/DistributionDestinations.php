<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class DistributionDestinations
{
    public static function all(): array
    {
        return [
            'bigshopper' => [
                'name' => 'Bigshopper',
                'source' => 'https://bigshopper.com/blog/how-to-show-your-products-on-bigshopper/',
                'setup' => 'After registering, send the product XML feed to your Bigshopper client manager for inclusion on its comparison sites. Bigshopper refreshes feed-based listings daily.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'csspartner' => [
                'name' => 'CSSPartner.io',
                'source' => 'https://csspartner.io/en/help/set-up-a-shop',
                'setup' => 'In the merchant portal, expand Prefer to give a feed URL and paste the Google Shopping XML URL. Select Validate & connect and verify that the next import picks up your offers.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'gowit' => [
                'name' => 'GoWit',
                'source' => 'https://docs.gowit.com/developer-setup/catalog-integration/feed-based-catalog-integration/',
                'setup' => 'In Admin > Dev Tools > Data Sources, add a Google Product Feed and enter its HTTPS URL. Confirm the advertiser association and review the scheduled import logs.',
                'kind' => 'advertising',
                'schema' => 'google_xml',
            ],
            'omacro' => [
                'name' => 'Omacro',
                'source' => 'https://omacro.com/help/sellers/product-feeds/online-product-feed-instructions/',
                'setup' => 'In the seller account, add the Google Merchant feed URL and choose one country per feed. Include brand, GTIN and manufacturer identifiers where available for product matching.',
                'kind' => 'shopping',
                'schema' => 'google_xml',
            ],
            'shoparize' => [
                'name' => 'Shoparize',
                'source' => 'https://business.shoparize.com/en/guides/product-feed-guide-for-direct-integration',
                'setup' => 'Submit the public RSS product feed URL in the Partner Portal for Direct Integration. Check that it loads without authentication and includes a price and currency for each offer.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'sizely' => [
                'name' => 'Sizely',
                'source' => 'https://www.sizely.store/be/en/partner',
                'setup' => 'Register a furniture shop and submit the Google Shopping RSS URL. Map product_width and product_length to width and depth using the same unit. Include product_height when available.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'woobsy' => [
                'name' => 'Woobsy',
                'source' => 'https://www.woobsy.com/merchants',
                'setup' => 'Enter your feed URL in the merchant portal, select Google Merchant Center XML, and choose the store country and currency. Use Test & Preview Feed before submitting.',
                'kind' => 'shopping',
                'schema' => 'google_xml',
            ],
        ];
    }
}
