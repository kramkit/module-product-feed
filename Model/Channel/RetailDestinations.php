<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class RetailDestinations
{
    public static function all(): array
    {
        return [
            'afdekzeilen_vergelijker' => [
                'name' => 'Afdekzeilen Vergelijker',
                'source' => 'https://afdekzeilenvergelijker.nl/aanbieder-aanmelden/',
                'setup' => 'Submit an HTTPS feed URL or upload the XML in the provider application. Map material, color and dimensions, and include fabric weight in grams per square metre in the description for field mapping.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'require' => 'material color size',
            ],
            'beslist' => [
                'name' => 'beslist.nl',
                'source' => 'https://www.beslist.nl/info/aansluiten%20op%20beslist.nl/',
                'setup' => 'Provide the Google Shopping feed during shop onboarding. Complete the feed review with beslist.nl and check that the prices in the approved source match the product pages.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'glow_k' => [
                'name' => 'GLOW.K',
                'source' => 'https://glow-k.de/en/shop-eintragen',
                'setup' => 'Submit the feed for Korean beauty products sold to Germany. Use EUR prices including VAT and enter the German delivery costs and delivery time in the shop application.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'haustechnik_preisvergleich' => [
                'name' => 'Haustechnik-Preisvergleich',
                'source' => 'https://haustechnik-preisvergleich.de/shop-anmelden',
                'setup' => 'Submit the XML feed URL and select the relevant building-services categories in the German retailer application. Use gross EUR prices and supply an EAN or manufacturer part number for product matching.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
                'identity' => true,
            ],
            'kalitrust' => [
                'name' => 'Kalitrust',
                'source' => 'https://kalitrust.com/list-your-watch-inventory/',
                'setup' => 'Paste the Google Shopping XML URL in your retailer space and authorize the sync. Use a catalog of eligible new or pre-owned watches and check the nightly update for stock changes.',
                'kind' => 'shopping',
                'schema' => 'google_xml',
            ],
            'miriyou' => [
                'name' => 'MiriYou',
                'source' => 'https://miriyou.com/en/partners',
                'setup' => 'Enter the shop URL, target country and Google Shopping XML link in the partner form. Check feed eligibility for your clothing and verify product images before the first catalog sync.',
                'kind' => 'shopping',
                'schema' => 'google_xml',
            ],
            'nosi' => [
                'name' => 'Nosi',
                'source' => 'https://trynosi.com/en/for-shops',
                'setup' => 'Send a public HTTPS perfume feed for a supported shop country and use that country’s currency. After approval, check the first nightly import and resolve any offers awaiting product matching.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'scharmach_css' => [
                'name' => 'Scharmach CSS',
                'source' => 'https://scharmach-css.com/dla-sklepow',
                'setup' => 'Provide your store address and Google Merchant XML feed URL in the retailer application. Confirm that products appear in the comparison catalog after onboarding.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
        ];
    }
}
