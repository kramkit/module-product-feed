<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class RegionalDestinations
{
    public static function all(): array
    {
        return [
            'cenufiltrs' => [
                'name' => 'CenuFiltrs',
                'source' => 'https://cenufiltrs.lv/en/faq/merchants',
                'setup' => 'Validate the public UTF-8 HTTPS feed with the retailer feed checker. Add the URL to your store and review the preview before the first catalog sync.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'delupe' => [
                'name' => 'Delupe',
                'source' => 'https://delupe.net/feed',
                'setup' => 'Provide your Google-format XML during shop onboarding. Include complete identifiers and delivery information, and refresh the source several times a day as stock or prices change.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
            ],
            'discount_ro' => [
                'name' => 'Discount.ro',
                'source' => 'https://discount.ro/pentru-magazine/',
                'setup' => 'Add the Google Merchant feed URL when registering the shop. Include a category, VAT-inclusive prices in RON, and GTINs or manufacturer part numbers to help match offers.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'RON',
                'require' => 'product_type',
            ],
            'iqpret' => [
                'name' => 'iQpret',
                'source' => 'https://iqpret.ro/parteneri',
                'setup' => 'Paste the hosted Google Shopping XML URL into the merchant registration form. After the first import, follow the store link in the confirmation and verify prices and stock.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'RON',
            ],
            'kaina24' => [
                'name' => 'Kaina24.lt',
                'source' => 'https://www.kaina24.lt/pardavejams/',
                'setup' => 'Give the merchant team the existing Google Merchant XML URL for validation. Check that prices, category assignments, and product links are correct when the offers appear.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'kainoteka' => [
                'name' => 'Kainoteka',
                'source' => 'https://kainoteka.lt/parduotuvems',
                'setup' => 'Enter the publicly accessible Google Merchant XML URL in the store application. Check the first imported prices and stock against the linked Lithuanian product pages.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'manokaina' => [
                'name' => 'ManoKaina.lt',
                'source' => 'https://manokaina.lt/lt/reklama-portale',
                'setup' => 'Choose Google Merchant in the shop application and provide the XML URL. Once the shop is listed, check that an imported product links to the expected offer.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'muninas' => [
                'name' => 'Muninas',
                'source' => 'https://muninas.lt/parduotuvems',
                'setup' => 'Provide the RSS feed URL to Muninas and include condition, category, and VAT-inclusive prices. Add barcodes or manufacturer references to help match products across shops.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
                'require' => 'product_type',
            ],
            'netseo_merchant' => [
                'name' => 'netSEO Merchant',
                'source' => 'https://www.netseomerchant.ro/pentru-magazine',
                'setup' => 'Use the XML feed import in your shop account and provide a standard Google Merchant feed. Review the imported prices, stock, and links before publishing the catalog.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'RON',
            ],
            'padangukaina24' => [
                'name' => 'padangukaina24.lt',
                'source' => 'https://padangukaina24.lt/pardavejams',
                'setup' => 'Send the Google Merchant XML URL to the tire comparison team. Include accurate tire sizes, manufacturers, stock, and a price per tire, then verify the matched models.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'parhainhinta' => [
                'name' => 'ParhainHinta.fi',
                'source' => 'https://parhainhinta.fi/kauppiaille',
                'setup' => 'Enter the feed URL in the merchant form and keep the submission ID to track processing. Include EANs where available so offers match existing products.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'pigiausiakaina' => [
                'name' => 'PigiausiaKaina.lt',
                'source' => 'https://pigiausiakaina.lt/',
                'setup' => 'Select the option to submit an existing feed and enter the Google Shopping XML URL. Verify that the accepted store listing links shoppers to the correct product pages.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'EUR',
            ],
            'pretuim' => [
                'name' => 'Prețuim',
                'source' => 'https://pretuim.ro/pentru-magazine',
                'setup' => 'Add the Google Shopping XML URL when registering a shop that delivers in Romania. Refresh it daily and include prices with VAT, stock, and images.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'RON',
            ],
            'srovname' => [
                'name' => 'Srovnáme.cz',
                'source' => 'https://www.srovname.cz/napoveda/xml-specifikace',
                'setup' => 'Provide a Google Merchant XML URL during shop registration. Include manufacturer, category, and EAN for matching, then check matching and dispatch information in the merchant area.',
                'kind' => 'comparison',
                'schema' => 'google_xml',
                'currency' => 'CZK',
            ],
        ];
    }
}
