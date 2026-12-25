# Channel presets

Choose a preset when creating a profile. Each preset supplies a preferred format, a field order, output names and row validation. Configure a separate Magento store view where the destination needs different content, currency, tax treatment or prices. Map destination category paths, condition codes, local availability and quantities using the merchant's actual data. Run an audit, inspect the preview and validate a sample in the destination before scheduling a feed.

- **Direct file** means the listed default layout follows the channel's documented file format. The destination controls feature eligibility, category policies, account setup and acceptance.
- **API creation** prepares an approved snapshot for [new seller listings](Listings.md). Each seller step requires separate review.
- **API update** stages canonical JSON Lines for an [existing marketplace listing](Marketplaces.md). The connector builds and sends a separate API request.
- **Handoff** means the file supplies source fields for an import template, transformation or API request. Review and complete the receiving schema before upload.
- **Custom** means the receiving partner supplies the contract. Use its field order, names and format.

The [template library](Library.md) contains 402 templates. Its 343 direct layouts cover 224 standard channel files, 95 assortment-specific files and 24 supplemental or inventory files. Five are API creation profiles, five are API updates, 45 are handoffs and four are custom layouts. The [direct directory](Destinations.md) groups primary files under 215 distinct destinations. Multiple templates can serve one destination. See the [full catalog](Templates.md), [retail data sources](RetailFiles.md) and [regional marketplaces](MarketFiles.md). See the affiliate and comparison-shopping handoff reference for Awin, impact.com, Tradedoubler, Daisycon, CJ, Kelkoo, PriceRunner, Geizhals, billiger.de, ShopMania and PriceMe.

## Advertising and retail catalogs

| Preset | Preferred file | Use |
| --- | --- | --- |
| ChatGPT · Product discovery | JSON Lines | Stable product discovery upload with typed country arrays, gallery images and grouped variants. |
| Google Shopping | XML | Primary product source. XML and quoted TSV are direct file formats. |
| Google Shopping · Apparel | XML | Primary source with size, color, gender and age-group checks for assortments that need these attributes. XML or TSV. |
| Google Shopping · Unit pricing | XML | Primary source with required measure and base measure. Supply both in the same unit family. XML or TSV. |
| Google Shopping · EU certification | XML | Required EPREL certification in `EC:EPREL:123456` form. Use the actual assigned registration. XML or TSV. |
| Google Shopping · Supplemental labels | TSV | Existing offer IDs with custom campaign labels. Attach the source to its primary feed. |
| Google Shopping · Local inventory | TSV | One actual location per profile. Map its store code, availability and optional stock quantity or pickup details. XML or TSV. |
| Google Shopping · Regional inventory | XML | Existing IDs, a configured region and a region-specific price or availability override. XML or TSV. |
| Meta Catalog | CSV | Primary Facebook and Instagram retail data. Supports CSV, TSV or RSS XML. |
| Meta Catalog · Apparel | CSV | Retail catalog with required color and size. Supports CSV, TSV or RSS XML. |
| Meta Catalog · Localization handoff | CSV | Translated fields, market and language metadata matched to existing content IDs. Adapt to the account's country and language override template. |
| Microsoft Shopping | TSV | Product data for Microsoft Merchant Center, with its text availability values. |
| Microsoft Shopping · Apparel | TSV | Microsoft Shopping source that requires the four apparel attributes. |
| TikTok Catalog | CSV | TikTok Ads Manager catalog with `sku_id` and channel-specific availability values. |
| TikTok Catalog · Product video | CSV | TikTok Ads Manager catalog with a required product video URL. |
| Pinterest Retail | CSV | Retail data for Product Pins with optional variant names and values. Supports CSV, TSV or RSS XML. |
| Pinterest · Supplemental country handoff | CSV | Existing IDs with country-specific price, availability and landing links. Check the current account template. |
| Pinterest · Supplemental language handoff | CSV | Existing IDs with translated titles and descriptions. Check the current account template. |

Specifications and account setup. [Google product data](https://support.google.com/merchants/answer/7052112?hl=en), [Google certification](https://support.google.com/merchants/answer/13528839), [Google local inventory](https://support.google.com/merchants/answer/14819809?hl=en), [Google regional inventory](https://support.google.com/merchants/answer/16786149?hl=en), [Meta product data](https://www.facebook.com/business/tools/shops/catalog-data?locale=en_GB), [Microsoft product attributes](https://help.ads.microsoft.com/apex/index/3/en-us/51084), [TikTok product parameters](https://ads.tiktok.com/resources/help/article/catalog-product-parameters), [Pinterest retail data sources](https://help.pinterest.com/en/business/article/before-you-get-started-with-catalogs), [Pinterest country and language data sources](https://help.pinterest.com/en/business/article/localize-your-catalog).

### ChatGPT product discovery

Use JSON Lines with the default layout. The discovery example leaves the seller blank to prevent accidental use of a sample identity. Map `seller_name` to your actual seller and `target_countries` to your configured destinations. For instance, `=US` supplies one country. The supported code list is US, CA and MX. The [stable OpenAI product upload specification](https://developers.openai.com/commerce/specs/file-upload/products?fields=required&version=currently-stable&view=table) describes US targeting for standard uploads, regardless of the destination column. Check your integration before supplying any other combination. Set the actual brand and verify the product page and image for each item.

Map all variant selections to supported color, size, material, gender and age group fields. The exporter uses the child SKU as `item_id` and the parent SKU as `group_id`. Each group needs consistent option names and unique combinations. The JSON file includes a boolean variation flag and an object of variant values. Standalone products omit these fields. Discovery export does not configure merchant onboarding, advertising or checkout.

### Stock and locations

Google's default inventory statuses come from the storefront's salability. Supply a store-local availability mapping for a local inventory profile. Use a real dated availability promise when publishing a preorder or backorder. A supplementary regional profile should use the prices of the corresponding store view or an appropriate availability-only layout. For TSV, enable quoted fields on the receiving Google data source.

## Price comparison

| Preset | Preferred file | Use |
| --- | --- | --- |
| idealo · Germany | CSV | German-market offers with VAT-inclusive EUR prices, actual delivery times and the DHL delivery cost column. Confirm the assigned delivery column when using a different carrier. |
| idealo · Germany unit pricing | CSV | Adds a merchant-supplied per-unit price in the required unit. |
| Ceneo · Poland | XML | Produces a base Ceneo structure with PLN prices, availability codes, photos and product attributes. Confirm the offer category and account requirements before upload. |
| Ceneo · Poland books | XML | Adds a required ISBN to the Ceneo handoff. |
| Heureka · Czechia | XML | Basic `SHOP/SHOPITEM` with Czech taxonomy, VAT-inclusive CZK and delivery lead time. |
| Heureka · Slovakia | XML | Basic `SHOP/SHOPITEM` with Slovak taxonomy, VAT-inclusive EUR and delivery lead time. |
| Heureka · Czechia books | XML | Czech book assortment with required EAN and ISBN. |
| Skroutz · Greece | XML | Basic product feed with EUR prices, VAT rate, delivery estimate, manufacturer, EAN, MPN and quantity. |
| Skroutz · Apparel handoff | XML | Adds required size, color, additional photos and group ID for a transformation into nested size variations. |

Ceneo presets supply base offer content. Complete any required category-specific and responsible-party records for the marketplace before import. Confirm Heureka categories and required delivery or legal attributes. Skroutz groups variants differently from a flat Magento SKU export. Prepare nested variations before using the apparel handoff. [idealo Germany](https://idealo.github.io/csv-importer/de/csv/), [Ceneo XML](https://www.ceneo.pl/poradniki/Instrukcja-tworzenia-pliku-XML), [Heureka Czechia XML](https://sluzby.heureka.cz/help/xml-feed/), [Heureka Slovakia XML](https://sluzby.heureka.sk/help/xml-file-specification/), [Skroutz product XML and validator](https://developer.skroutz.gr/products/xml_feed/).

## Marketplace handoffs

| Preset | Preferred file | Use |
| --- | --- | --- |
| Amazon · Listing content handoff | JSON Lines | Product copy, images and category-specific Product Type Definitions mapping. |
| Amazon · Merchant-fulfilled offer handoff | JSON Lines | Offer price and actual merchant-managed stock. |
| Amazon · FBA offer handoff | JSON Lines | Price and the assigned Amazon fulfillment channel. Use Amazon's fulfillment workflow for FBA inventory. |
| eBay · Listing handoff | JSON Lines | Inventory item content, category, marketplace and condition code. |
| eBay · Price and quantity handoff | JSON Lines | Update data for an existing eBay offer. |
| bol.com · Offer handoff | JSON Lines | EAN, price, condition, delivery promise and stock. |
| bol.com · Product content handoff | JSON Lines | EAN with localized copy, classification and image assets. |
| Kaufland · Inventory handoff | CSV | EAN, offer reference, price, condition, stock and lead time. |
| Kaufland · Product content handoff | CSV | EAN, localized copy, image assets and category-specific product data. |
| Allegro · Offer handoff | JSON Lines | Existing product, offer prices and stocks, marketplace and delivery code. |
| Allegro · Product content handoff | JSON Lines | Product set fields for a category-specific listing transformation. |

Use current destination schemas for nested attributes and API credentials. Amazon JSON Lines is a flat handoff. Transform it into the Selling Partner API `JSON_LISTINGS_FEED` contract or the Listings Items API request. Use extra care with Kaufland bulk inventory imports because a full inventory feed may replace the data for that storefront. [Amazon listing feed types](https://developer-docs.amazon/sp-api/docs/listings-feed-type-values), [eBay listing creation](https://developer.ebay.com/develop/guides/sell/listing-creation), [bol retailer offers](https://api.bol.com/retailer/public/Retailer-API/v11/functional/offer-api/offer-api.html), [bol product content](https://api.bol.com/retailer/public/Retailer-API/suppliers/product-content.html), [Kaufland inventory imports](https://sellerapi.kaufland.com/?page=inventory-files), [Allegro product offers](https://developer.allegro.pl/documentation/).

## Custom partner files

| Preset | Preferred file | Use |
| --- | --- | --- |
| Custom partner · Catalog | JSON Lines | Full product data with the broadest set of canonical fields. |
| Custom partner · Inventory | JSON Lines | Availability, prices, quantity and warehouse fields. |
| Custom partner · Product identity | CSV | Manufacturer-assigned identifiers and taxonomy. |
| Custom partner · Product content | JSON | Copy, images, branding and language. |

The profile's output layout accepts a JSON object. In `fields`, each key is a canonical source field and each value is the exact output name. Field order follows the object order. Include every required field. Output names must be unique ignoring case and use letters, digits, underscores, dots or hyphens. CSV, TSV and JSON also accept spaces inside names. XML can use custom `root` and `item` elements, which produce a flat envelope with no namespace. Start with a custom preset for a new partner. Keep the layout empty to use the preset defaults.

```json
{
  "root": "inventory",
  "item": "offer",
  "fields": {
    "id": "sku",
    "title": "name",
    "price": "price",
    "quantity": "quantity"
  }
}
```

For a semicolon-delimited CSV, add `"delimiter": ";"` to the layout object. A pipe or comma is also supported. TSV always uses a tab. A header import can set a custom CSV separator. Use the partner's requested separator and check how its parser handles quoted values.

A renamed or reduced layout can change direct-file compatibility. The Google and Meta CSV defaults preserve the original headers. For additional mapped fields in CSV, select them explicitly in the layout. XML and JSON preserve literal cell values. CSV and TSV quote values and prefix spreadsheet formula-like values with an apostrophe. Use JSON Lines where a partner expects one object per line. CSV and TSV include one header; JSON is an array of objects.

Optional mapping examples include a comma-separated list of additional image URLs, a valid ISO 8601 sale date range, a real fulfillment code, shipping cost such as `0.00 EUR`, weight such as `0.8 kg`, or a language such as `nl-BE`. Enter the true product condition. For Google identifiers, only declare absence after verifying that the item has no required manufacturer identifiers. For used, refurbished or regulated goods, check destination-specific requirements.

The feed audit validates input data locally. Before publication, the module also streams the generated file to check its structure, required values and row count. Validate the published preview in the receiving account to confirm ingest, policies, stock and landing-page consistency.
