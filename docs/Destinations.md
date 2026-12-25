# Direct destinations

The module has **215 direct destinations**. Each has a named receiving service, a standard product file, setup instructions and a receiver reference. The shopping, advertising, affiliate and social commerce filter covers **133** of these. The other **82** services use product feeds for search, recommendations, customer engagement, creative work, reviews and catalog operations.

## What to count

A destination is a receiving product or service. One destination can accept several files. A regional layout, an alternative format, a supplemental update or an assortment does not increase its count. Multiple sites in the same syndication network count once for a single submission. Distinct services can accept the same Google Merchant or Meta catalog format. A documented file import can involve entering a URL, mapping fields in the receiving account, applying for a listing or handing a file to an account manager.

Use the receiving guide in each row to check market coverage and onboarding. Local verification tests the file structure and mapped offer. The customer must confirm the resulting import, item eligibility and advertising approval in the destination account. The module sends nothing when opening the library or comparing a sample.

| Category | Direct destinations | Included in shopping and advertising filter |
| --- | ---: | --- |
| Shopping and product discovery | 14 | Yes |
| Price comparison | 70 | Yes |
| Marketplaces | 3 | Yes |
| Advertising | 22 | Yes |
| Affiliate networks | 13 | Yes |
| Social commerce | 11 | Yes |
| Creative tools | 8 | No |
| Product reviews | 4 | No |
| Store search | 14 | No |
| Recommendations | 4 | No |
| Shopping assistants | 25 | No |
| Email and customer engagement | 19 | No |
| Price monitoring | 3 | No |
| Catalog analytics | 3 | No |
| Catalog management | 2 | No |

## Choose and check a file

1. Open the template library and keep **Direct channel layouts** and **Show one match per destination** selected. Select a category and enter a name, currency or field. Clear grouping for other primary formats. See [all templates](Templates.md) for supplemental and handoff options.
2. Select **Destination guide** and confirm the accepted input, currency, market and required categories. Use a store view priced in the target currency. The exporter never converts money simply by changing the preset.
3. Select **Use in draft**. Review inherited mappings and remove custom output columns if the recipient expects the default contract. Resolve blocking fields on a known SKU. Compare a second item that is unavailable or discounted.
4. Run the whole catalog audit and generate a candidate with review enabled. Verify the delivered URL or uploaded file in the receiving account before scheduling. Do not send internal costs or private catalog fields to a public comparison service.

List direct services or inspect a service and all its primary file contracts using the destination code in the directory.

~~~sh
bin/magento kramkit:feed destinations
bin/magento kramkit:feed destinations kelkoo
bin/magento kramkit:feed destinations applovin
~~~

The first template in each service is its default. The JSON lists canonical fields, output columns, accepted direct formats, source link, currency and any additional rules. The service code can differ from the template ID. For example, kelkoo_direct and cj_direct are primary XML templates. The older kelkoo and cj profiles remain partner handoffs.

## Values to check before publication

- **Google and Meta imports.** Shared presets use a conservative set of required catalog fields. A recipient may accept a smaller set or ask for category-specific data. Match item IDs, the landing price and the advertised stock. Some receivers read the RSS title, description and link without a namespace. The exporter chooses the correct form for the preset.
- **Delivery.** For the Google XML templates with a country in the Shipping column, supply shipping_cost as a nonnegative amount with the offer currency. The writer creates g:shipping with g:country and g:price. Zero means free delivery. No delivery charge is inferred from the store configuration.
- **Axon.** Map the variant SKU and parent item ID consistently with the purchase event. Use a JPEG or PNG URL. Supply the complete sale_price_effective_date range for promotions. The file includes separate UTC start and end values. Check the pixel and catalog currency in the account.
- **EasyPlatform.** Use case-insensitive unique IDs made from ASCII letters, digits, hyphens or underscores. Use one country and currency per catalog. The file contains numeric prices. Confirm the minimum image dimensions separately.
- **Sizing.** For Sizely, map product_width to the width and product_length to the depth, with the same unit. Screen the images, text, product class and variant options for the intended vertical. Local validation does not download or inspect catalog photos.

## Directory

The first column links to the receiving service’s documentation or merchant application. The listed template is the default primary file. A dash under currency means that the template allows a store-selected currency, subject to account requirements. Shipping identifies a fixed nested shipping country only.

### Shopping and product discovery · 14

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [BestPeek](https://www.bestpeek.com/shopping/partners) | `bestpeek` | `bestpeek` | Google XML | — | — | Select the Google Merchant XML option for catalog onboarding. Keep feeds in the target market’s currency and confirm the expected refresh window for the selected marketplace. |
| [Brainy Prices](https://prices.brainy.ae/retailers.html) | `brainy_prices` | `brainy_prices` | Google XML | AED | — | Submit a Merchant XML source for UAE shopping searches. Check local prices and follow the published product link from a verified offer. |
| [ChatGPT · Product discovery](https://developers.openai.com/commerce/specs/file-upload/products?fields=required&version=currently-stable&view=table) | `chatgpt` | `chatgpt` | JSONL | — | — | Stable file upload for discovery. Map a seller name and target countries such as US. Use the default JSON Lines layout. |
| [DaPitch](https://sticks.dapitch.com/for-shops) | `dapitch` | `dapitch` | Google XML | — | — | Supply a Google XML URL for the stick catalog and declare destination countries. Identify each stick model and confirm the submitted price for each supported market. |
| [Fashnal](https://fashnal.com/articles/price-comparison-sites) | `fashnal` | `fashnal` | Google XML | — | — | Import the Merchant XML for the fashion store. Keep size, color and group references on sellable variants so the compared listing opens at the selected product. |
| [FAVI · Retail product XML](https://help.favionline.com/en/basic-information-xml) | `favi` | `favi` | XML | — | — | Localized offers for FAVI with a detailed category, gross price and HTTPS product and image links. |
| [GLAMI · Available fashion variants](https://help.glami.info/xml-feed/xml-feed-mandatory-parameters) | `glami` | `glami` | XML | — | — | In-stock fashion offers with a localized category, nested size and color parameters and gross price. Map delivery date to zero. |
| [Google Shopping](https://support.google.com/merchants/answer/7052112?hl=en) | `google` | `google` | XML, TSV | — | — | Primary Merchant Center product data. |
| [Kalitrust](https://kalitrust.com/list-your-watch-inventory/) | `kalitrust` | `kalitrust` | Google XML | — | — | Paste the Google Shopping XML URL in your retailer space and authorize the sync. Use a catalog of eligible new or pre-owned watches and check the nightly update for stock changes. |
| [Marques de France](https://www.marques-de-france.fr/faq/comment-referencer-vos-produits-avec-lengow-channable-ou-un-flux-maison/) | `marques_de_france` | `marques_de_france` | Google XML | EUR | — | Connect the hosted XML in the brand listing workflow. Scope the feed to eligible French-made products, check availability and keep one group ID across related sizes and colors. |
| [Microsoft Shopping](https://help.ads.microsoft.com/apex/index/3/en-us/51084) | `microsoft` | `microsoft` | TSV | — | — | Microsoft Merchant Center product attributes with a tab-separated data source. |
| [MiriYou](https://miriyou.com/en/partners) | `miriyou` | `miriyou` | Google XML | — | — | Enter the shop URL, target country and Google Shopping XML link in the partner form. Check feed eligibility for your clothing and verify product images before the first catalog sync. |
| [Omacro](https://omacro.com/help/sellers/product-feeds/online-product-feed-instructions/) | `omacro` | `omacro` | Google XML | — | — | In the seller account, add the Google Merchant feed URL and choose one country per feed. Include brand, GTIN and manufacturer identifiers where available for product matching. |
| [Woobsy](https://www.woobsy.com/merchants) | `woobsy` | `woobsy` | Google XML | — | — | Enter your feed URL in the merchant portal, select Google Merchant Center XML, and choose the store country and currency. Use Test & Preview Feed before submitting. |

### Price comparison · 70

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Afdekzeilen Vergelijker](https://afdekzeilenvergelijker.nl/aanbieder-aanmelden/) | `afdekzeilen_vergelijker` | `afdekzeilen_vergelijker` | Google XML | — | — | Submit an HTTPS feed URL or upload the XML in the provider application. Map material, color and dimensions, and include fabric weight in grams per square metre in the description for field mapping. |
| [Bakprijzen](https://bakprijzen.nl/voor-winkels/) | `bakprijzen` | `bakprijzen` | Google XML | EUR | — | Submit the baking supply assortment with stable SKUs, EANs, VAT-inclusive prices and stock. Give the receiving service the shipping thresholds for the Netherlands and Belgium. |
| [BatterijKostenCheck](https://batterijkostencheck.nl/aanbieder-aanmelden.php) | `batterijkostencheck` | `batterijkostencheck` | Google XML | EUR | — | Supply the Dutch home battery feed in the provider application. Check the complete system price and whether any required meter is included. Confirm image rights separately. |
| [beslist.nl](https://www.beslist.nl/info/aansluiten%20op%20beslist.nl/) | `beslist` | `beslist` | Google XML | — | — | Provide the Google Shopping feed during shop onboarding. Complete the feed review with beslist.nl and check that the prices in the approved source match the product pages. |
| [Bigshopper](https://bigshopper.com/blog/how-to-show-your-products-on-bigshopper/) | `bigshopper` | `bigshopper` | Google XML | — | — | After registering, send the product XML feed to your Bigshopper client manager for inclusion on its comparison sites. Bigshopper refreshes feed-based listings daily. |
| [Buscapé Argentina](https://buscape.com.ar/comercios) | `buscape_ar` | `buscape_ar` | Google XML | ARS | — | Choose the Google Shopping XML option in the store registration and supply the feed URL. Check the brand, category and final offer on the Argentine site. |
| [CenuFiltrs](https://cenufiltrs.lv/en/faq/merchants) | `cenufiltrs` | `cenufiltrs` | Google XML | EUR | — | Validate the public UTF-8 HTTPS feed with the retailer feed checker. Add the URL to your store and review the preview before the first catalog sync. |
| [Cheapita](https://www.cheapita.com/info/feed-eisen-voor-winkels) | `cheapita` | `cheapita` | Google XML | EUR | NL | Give the store service an XML feed with EAN or manufacturer references. Include shipping to the Netherlands so the comparison uses the complete delivered price. Use HTTPS links and images at least 500 pixels wide. |
| [Compar.be](https://compar.be/webshop-toevoegen) | `compar_be` | `compar_be` | Google XML | EUR | BE | Add the webshop and enter its product feed URL. Include a verified EAN on every offer and Belgian VAT in the displayed price. Check delivery costs. |
| [Compare the Bricks](https://comparethebricks.com/en-gb/for-retailers/?source=footer) | `comparethebricks` | `comparethebricks` | Google XML | — | — | Supply the feed link in the retailer application for construction sets. Include a barcode on each sellable set and check stock and price on the matched set page. |
| [Compari.ro](https://www.compari.ro/static/feed-requirements.html) | `compari_ro` | `compari_ro` | XML | RON | — | Submit a Romanian comparison catalog with gross RON prices, manufacturer part numbers and the maximum delivery time in working days. An unavailable product uses NO. |
| [CSSPartner.io](https://csspartner.io/en/help/set-up-a-shop) | `csspartner` | `csspartner` | Google XML | — | — | In the merchant portal, expand Prefer to give a feed URL and paste the Google Shopping XML URL. Select Validate & connect and verify that the next import picks up your offers. |
| [Delupe](https://delupe.net/feed) | `delupe` | `delupe` | Google XML | — | — | Provide your Google-format XML during shop onboarding. Include complete identifiers and delivery information, and refresh the source several times a day as stock or prices change. |
| [Discount.ro](https://discount.ro/pentru-magazine/) | `discount_ro` | `discount_ro` | Google XML | RON | — | Add the Google Merchant feed URL when registering the shop. Include a category, VAT-inclusive prices in RON, and GTINs or manufacturer part numbers to help match offers. |
| [GLOW.K](https://glow-k.de/en/shop-eintragen) | `glow_k` | `glow_k` | Google XML | EUR | — | Submit the feed for Korean beauty products sold to Germany. Use EUR prices including VAT and enter the German delivery costs and delivery time in the shop application. |
| [guenstiger.de · Germany](https://static.guenstiger.de/download/ProductFileInstructionsguenstiger.pdf) | `guenstiger` | `guenstiger` | CSV, TSV | EUR | — | German price comparison offers with gross EUR and merchant-supplied delivery details. |
| [Haustechnik-Preisvergleich](https://haustechnik-preisvergleich.de/shop-anmelden) | `haustechnik_preisvergleich` | `haustechnik_preisvergleich` | Google XML | EUR | — | Submit the XML feed URL and select the relevant building-services categories in the German retailer application. Use gross EUR prices and supply an EAN or manufacturer part number for product matching. |
| [Heureka · Czechia](https://sluzby.heureka.cz/help/xml-feed/) | `heureka` | `heureka` | XML | CZK | — | Basic XML with Czech taxonomy, VAT-inclusive CZK and a mapped delivery lead time. |
| [Hintakaveri](https://hintakaveri.fi/sv/kaupoille) | `hintakaveri` | `hintakaveri` | Google XML | EUR | FI | Supply the store’s own product feed via the direct submission route. Use EANs to match Finnish offers and check ranking by the price including delivery. |
| [Hintaseuranta](https://hintaseuranta.fi/en/kauppiasinfo) | `hintaseuranta` | `hintaseuranta` | Google XML | EUR | FI | Register the Finnish product source with the merchant service. Include VAT, availability and shipping to Finland. Supply EANs for matching and check the service’s column mapping. |
| [HobbyHound](https://hobbyhound.eu/en/for-shops) | `hobbyhound` | `hobbyhound` | Google XML | — | — | Publish a dedicated feed of eligible hobby products and send the URL to the shop service. Include EANs to disambiguate matching items from different shops. |
| [Hundmatspriser](https://hundmatspriser.se/for-butiker) | `hundmatspriser` | `hundmatspriser` | Google XML | SEK | — | Submit the Swedish dog food assortment with a Google Shopping feed link. Limit offers to available packs and verify product size and price against the online shop. |
| [idealo · Germany](https://idealo.github.io/csv-importer/de/csv/) | `idealo` | `idealo` | CSV | EUR | — | VAT-inclusive EUR offers with delivery time and a DHL shipping column. |
| [iQpret](https://iqpret.ro/parteneri) | `iqpret` | `iqpret` | Google XML | RON | — | Paste the hosted Google Shopping XML URL into the merchant registration form. After the first import, follow the store link in the confirmation and verify prices and stock. |
| [Jagtpris](https://jagtpris.dk/for-butikker/) | `jagtpris` | `jagtpris` | Google XML | DKK | — | Send the retailer link for eligible hunting products to Jagtpris. Check matching against the product model and price displayed by the Danish shop. |
| [Jemfra](https://jemfra.se/om) | `jemfra` | `jemfra` | Google XML | SEK | — | Submit the shop’s Google Shopping XML feed for Swedish comparisons. Confirm the tracked products and inspect incoming referral traffic after activation. |
| [Kaina24.lt](https://www.kaina24.lt/pardavejams/) | `kaina24` | `kaina24` | Google XML | EUR | — | Give the merchant team the existing Google Merchant XML URL for validation. Check that prices, category assignments, and product links are correct when the offers appear. |
| [Kainoteka](https://kainoteka.lt/parduotuvems) | `kainoteka` | `kainoteka` | Google XML | EUR | — | Enter the publicly accessible Google Merchant XML URL in the store application. Check the first imported prices and stock against the linked Lithuanian product pages. |
| [Kelkoo](https://docs.kelkoogroup.com/for-advertisers/product-data/product-data-feed) | `kelkoo` | `kelkoo_direct` | Google XML | — | — | Select the Google Shopping XML format when registering the merchant product feed. Confirm landing prices and delivery information in the country of sale. |
| [Kust.ee](https://kust.ee/en/for-merchants) | `kust` | `kust` | Google XML | EUR | — | Provide the XML address in the Estonian merchant form. Confirm recorded shop details and match each local price with the linked offer. |
| [ManoKaina.lt](https://manokaina.lt/lt/reklama-portale) | `manokaina` | `manokaina` | Google XML | EUR | — | Choose Google Merchant in the shop application and provide the XML URL. Once the shop is listed, check that an imported product links to the expected offer. |
| [Muninas](https://muninas.lt/parduotuvems) | `muninas` | `muninas` | Google XML | EUR | — | Provide the RSS feed URL to Muninas and include condition, category, and VAT-inclusive prices. Add barcodes or manufacturer references to help match products across shops. |
| [Nabava.net](https://www.nabava.net/clanci/blog/specifikacija-cjenika-2869t6) | `nabava` | `nabava` | XML | EUR | — | Send the Croatian price list with VAT-inclusive EUR amounts. Match in_stock and out_of_stock to the store’s actual fulfillment options when setting up the import. |
| [netSEO Merchant](https://www.netseomerchant.ro/pentru-magazine) | `netseo_merchant` | `netseo_merchant` | Google XML | RON | — | Use the XML feed import in your shop account and provide a standard Google Merchant feed. Review the imported prices, stock, and links before publishing the catalog. |
| [Nosi](https://trynosi.com/en/for-shops) | `nosi` | `nosi` | Google XML | — | — | Send a public HTTPS perfume feed for a supported shop country and use that country’s currency. After approval, check the first nightly import and resolve any offers awaiting product matching. |
| [padangukaina24.lt](https://padangukaina24.lt/pardavejams) | `padangukaina24` | `padangukaina24` | Google XML | EUR | — | Send the Google Merchant XML URL to the tire comparison team. Include accurate tire sizes, manufacturers, stock, and a price per tire, then verify the matched models. |
| [ParhainHinta.fi](https://parhainhinta.fi/kauppiaille) | `parhainhinta` | `parhainhinta` | Google XML | EUR | — | Enter the feed URL in the merchant form and keep the submission ID to track processing. Include EANs where available so offers match existing products. |
| [PigiausiaKaina.lt](https://pigiausiakaina.lt/) | `pigiausiakaina` | `pigiausiakaina` | Google XML | EUR | — | Select the option to submit an existing feed and enter the Google Shopping XML URL. Verify that the accepted store listing links shoppers to the correct product pages. |
| [ponodo](https://www.ponodo.com/en-gb/for-merchants/) | `ponodo` | `ponodo` | Google XML | — | — | Use the direct shop registration option to enter a fixed Google feed address in the merchant area. Verify model matches and delivery amounts on the intended country site. |
| [PrecioReal](https://precioreal.com/para-tiendas) | `precioreal` | `precioreal` | Google XML | EUR | ES | Share a Spanish Google Shopping XML feed with the store team. Match variants by EAN and model, preserve condition and include the mainland delivery charge. |
| [preisgenau.de](https://www.preisgenau.de/haendler) | `preisgenau` | `preisgenau` | Google XML | EUR | — | Register a Google Shopping product source for Germany via HTTPS. Use the retailer’s regular refresh schedule and confirm that the shop links resolve to the priced selection. |
| [Preismarkt](https://preismarkt.ch/en/hilfe/shop-anbinden) | `preismarkt` | `preismarkt` | Google XML | CHF | — | In the Swiss shop portal, configure the XML URL as an automatic import. Confirm CHF amounts and reconcile the imported articles with the shop. |
| [Prețuim](https://pretuim.ro/pentru-magazine) | `pretuim` | `pretuim` | Google XML | RON | — | Add the Google Shopping XML URL when registering a shop that delivers in Romania. Refresh it daily and include prices with VAT, stock, and images. |
| [Pricemania.sk](https://www.pricemania.sk/specifikacia-xml-feedu/) | `pricemania` | `pricemania` | XML | EUR | — | Use a stable Slovak catalog URL. Supply gross EUR, minimum shipping cost and dispatch days from 0 to 49, or 50 for details in store. Unavailable products use 100. |
| [PriceOnline](https://www.priceonline.dk/commerce-hub) | `priceonline` | `priceonline` | Google XML | DKK | — | Add the Merchant XML source to Commerce Hub. Review missing EANs, broken images and short titles in its product checks before activating the catalog. |
| [PriceVary](https://pricevary.com/retailers/connect) | `pricevary` | `pricevary` | Google XML | — | — | Use the retailer connection form to share a Google Merchant feed link. Verify the products matched against your price list and the store address displayed with each offer. |
| [Pricewatcha](https://pricewatcha.com/en/merchants) | `pricewatcha` | `pricewatcha` | Google XML | — | — | Use the merchant program’s feed URL option. Provide each exact retail variant and verify that matching, availability and price history use the correct offer. |
| [Pricuro](https://pricuro.com/uk/for-retailers/feed-specification) | `pricuro` | `pricuro` | Google XML | — | — | Submit one public HTTPS feed per country. Use new items with local titles and gross prices. Check GTIN or brand and MPN matches on the country site. |
| [Prijsflitser](https://prijsflitser.nl/voor-winkels) | `prijsflitser` | `prijsflitser` | Google XML | EUR | NL | Submit the webshop feed for daily processing. Confirm the price, photo, stock and shipping charge in the Dutch listing after matching. |
| [Prisbas](https://www.prisbas.se/for-butiker/feed) | `prisbas` | `prisbas` | Google XML | SEK | — | Give the retailer service an accessible RSS URL for the Swedish assortment. Keep regular and sale prices separate and confirm the displayed reduction on one discounted item. |
| [Prisfyren](https://prisfyren.se/for-butiker) | `prisfyren` | `prisfyren` | Google XML | SEK | SE | Include the Google XML URL in the store application. Supply Swedish prices and stock and attach the shipping amount for final-price comparisons. |
| [Prisjakt / PriceSpy · Retail offers](https://developer.prisjakt.nu/docs/sections/for-shops/offer-inventory/feeds/offer/formats/) | `prisjakt` | `prisjakt` | CSV, XML | — | — | Retail offers with the Prisjakt price, availability and condition fields. |
| [Prizavo](https://www.prizavo.de/fuer-haendler) | `prizavo` | `prizavo` | Google XML | EUR | DE | Submit a hosted HTTPS XML file up to 64 MB for new products in Germany. Include GTIN and the delivery charge used in price ranking. |
| [Produkttjek](https://produkttjek.dk/for-butikker) | `produkttjek` | `produkttjek` | Google XML | DKK | — | Submit the file in the merchant registration and use prices in Danish kroner. Include EANs and keep the in-stock selection up to date for published comparisons. |
| [RedPrice](https://www.redprice.co.uk/list-your-shop/) | `redprice` | `redprice` | Google XML | GBP | — | Use List your shop to submit the UK store’s Google Shopping source. Verify brand and stock matching, then check the checkout price on the linked landing page. |
| [Scharmach CSS](https://scharmach-css.com/dla-sklepow) | `scharmach_css` | `scharmach_css` | Google XML | — | — | Provide your store address and Google Merchant XML feed URL in the retailer application. Confirm that products appear in the comparison catalog after onboarding. |
| [Shoparize](https://business.shoparize.com/en/guides/product-feed-guide-for-direct-integration) | `shoparize` | `shoparize` | Google XML | — | — | Submit the public RSS product feed URL in the Partner Portal for Direct Integration. Check that it loads without authentication and includes a price and currency for each offer. |
| [Shopit](https://shopit.se/lagg-till-din-butik) | `shopit` | `shopit` | Google XML | — | — | Register your shop and XML feed for daily import. Verify shop details, country, variant IDs and the price shown for the linked store before enabling scheduled updates. |
| [Shopperazzi](https://www.shopperazzi.com/uk/partners/join) | `shopperazzi` | `shopperazzi` | Google XML | GBP | — | Choose the product feed URL in the UK partner form. Use VAT-inclusive GBP amounts and keep the XML available for regular fetches. Use plain descriptions and images of at least 250 by 250 pixels. |
| [Shopping Total](https://shoppingtotal.ch/en/publish-products-on-shopping-total/) | `shopping_total` | `shopping_total` | Google XML | CHF | — | Send the Swiss storefront’s XML URL through product onboarding. Verify the catalog language, CHF gross prices and product links in the Swiss listing. |
| [Sizely](https://www.sizely.store/be/en/partner) | `sizely` | `sizely` | Google XML | — | — | Register a furniture shop and submit the Google Shopping RSS URL. Map product_width and product_length to width and depth using the same unit. Include product_height when available. |
| [Srovnáme.cz](https://www.srovname.cz/napoveda/xml-specifikace) | `srovname` | `srovname` | Google XML | CZK | — | Provide a Google Merchant XML URL during shop registration. Include manufacturer, category, and EAN for matching, then check matching and dispatch information in the merchant area. |
| [The Comparator](https://thecomparator.tech/retailers/) | `thecomparator` | `thecomparator` | Google XML | — | — | Submit a Google Merchant XML source through the retailer workflow. Agree on a refresh schedule and check the last price verification date for matched products. |
| [TodoAirsoft](https://todoairsoft.com/feed) | `todoairsoft` | `todoairsoft` | Google XML | EUR | — | Submit the eligible shop assortment for Spanish price comparisons. Use VAT-inclusive EUR amounts and provide island coverage, mainland freight and free shipping thresholds separately. |
| [Touslesprix](https://affiliation.touslesprix.com/v5/) | `touslesprix` | `touslesprix` | Google XML | EUR | FR | Register the live French product feed with the merchant program. Include EANs for product matching and check each displayed offer against its shipping terms. |
| [Tá Caro](https://www.tacaro.pt/lojas) | `tacaro` | `tacaro` | Google XML | EUR | — | Provide the Portuguese shop’s Google feed through store onboarding and confirm ownership. Check the first dated price against the local product page after the nightly update. |
| [VantaSpec](https://vantaspec.com/for-retailers) | `vantaspec` | `vantaspec` | Google XML | GBP | — | Register a UK PC parts feed with the retailer service. Include a part number or barcode for matching the exact component. Confirm prices against the UK store. Distinguish used, refurbished and open-box stock. |
| [Wherbi](https://wherbi.com/business) | `wherbi` | `wherbi` | Google XML | — | — | Use one product feed link per country in the shop application. Match the exact model and variant by barcode and review the total delivered price. |
| [Würfelcheck](https://wuerfelcheck.de/haendler) | `wuerfelcheck` | `wuerfelcheck` | Google TSV | EUR | — | Supply a tab-delimited Google feed of games by URL. Include GTINs so the site can match offers automatically. Verify the gross price and stock after processing. |
| [Zboží.cz · Czechia](https://napoveda.sklik.cz/reklamy/xml-feed/specifikace/) | `zbozi` | `zbozi` | XML | CZK | — | Czech product comparison offers with VAT-inclusive CZK and dispatch lead time in whole days. |

### Marketplaces · 3

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Global Mario](https://globalmario.com/en/feed-tools) | `global_mario` | `global_mario` | Google XML | — | — | In Product import, set Feed URL to the accessible HTTPS XML source. Check plan access and confirm which identifiers control storefront removals before the first scheduled refresh. |
| [Skroutz · Greece](https://developer.skroutz.gr/products/xml_feed/) | `skroutz` | `skroutz` | XML | EUR | — | Base product XML including current price, VAT, delivery estimate and counted stock. |
| [UC Marketplace](https://uc-marketplace.readme.io/docs/connecting-a-google-shopping-product-feed-to-the-marketplace-via-fuse) | `uc_marketplace` | `uc_marketplace` | Google XML | — | — | Supply the RSS feed URL to the UC team for the Fuse connector. Map categories to Google product categories and include availability in the same file. |

### Advertising · 22

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [AdRoll · Dynamic Ads](https://help.adroll.com/hc/en-us/articles/37457052225805-Connect-your-Product-Feed-to-AdRoll) | `adroll` | `adroll` | CSV, TSV | — | — | Delimited product feed with product IDs matching the AdRoll Pixel. |
| [AppLovin Axon](https://support.applovin.com/en/growth/promoting-your-websites/dynamic-catalog/dynamic-product-catalog) | `applovin` | `applovin` | CSV | — | — | Configure a variant catalog CSV endpoint. Reconcile id and itemId with the corresponding item variant and item IDs in the pixel and check the daily catalog sync. Supply sale_price_effective_date for every promotional price. |
| [Bantoa](https://business.bantoa.com/en/social-app/integration) | `bantoa` | `bantoa` | Google XML | — | — | Provide your Google Shopping XML URL for Social App onboarding. Use product images of at least 600 by 600 pixels and review the category and size mapping before campaign use. |
| [BlueWinston](https://www.bluewinston.com/tutorials/ga4-labelizer/) | `bluewinston` | `bluewinston` | Google XML | — | — | In GA4 Labelizer, select Product Feed and add the hosted XML URL. Map the product ID, page URL and image tags, and match the IDs to the ones used in your GA4 events. |
| [Criteo · Commerce Growth](https://help.criteo.com/kb/guide/en/set-up-your-product-catalog-x21HrwcuTy/Steps/775589) | `criteo` | `criteo` | XML | — | — | Google-format RSS catalog for a Commerce Growth Product Feed URL. |
| [Delta Projects · Dynamic Ads](https://docs.deltaprojects.com/html5/feeds/feed_xml.html) | `delta_projects` | `delta_projects` | XML | — | — | Basic Google-format RSS for Delta Projects feed-based creatives. |
| [EasyPlatform](https://easyplatform.com/news.php?id=546) | `easyplatform` | `easyplatform` | XML | — | — | Register a product feed for one country and currency. Check that numeric amounts match the campaign currency and that the product photos use supported image types. Use case-insensitive unique IDs and images of at least 250 by 250 pixels. |
| [GoAdserver](https://www.goadserver.com/docs/product-feeds/) | `goadserver` | `goadserver` | Google XML | — | — | Under Feeds &gt; Product catalogues, add the Google Merchant XML URL to your native or banner campaign. Keep the source within 20 MB and 5,000 products. |
| [GoWit](https://docs.gowit.com/developer-setup/catalog-integration/feed-based-catalog-integration/) | `gowit` | `gowit` | Google XML | — | — | In Admin &gt; Dev Tools &gt; Data Sources, add a Google Product Feed and enter its HTTPS URL. Confirm the advertiser association and review the scheduled import logs. |
| [Meta Catalog](https://www.facebook.com/business/tools/shops/catalog-data?locale=en_GB) | `meta` | `meta` | CSV, TSV, XML | — | — | Retail product data for Meta Commerce Manager. |
| [Moloco Ads · E-commerce](https://help.moloco.com/hc/en-us/articles/1500004299001-Integrate-product-feed-to-Dynamic-Product-Ad-DPA) | `moloco` | `moloco` | CSV, TSV | — | — | E-commerce product feed with category paths and IDs matching mobile attribution events. |
| [Polsat Media](https://www.polsatmedia.pl/bin/ef59bcf1bd3848a9f3e8983b65188ea0/Technical_specification_PM_display_31102025.pdf#page=63) | `polsat_media` | `polsat_media` | Google XML | — | — | Provide an HTTPS Google RSS feed for the Perfo product ad placement. Include at least 12 products, keep the URL directly accessible, and provide the logo as a separate asset. |
| [Rakuten Advertising](https://rakutenadvertising.com/product-feed-specification/) | `rakuten_advertising` | `rakuten_advertising` | Google TSV | — | — | Provide a Google Product Feed TSV for your Rakuten Advertising campaign. Include the Google category and GTIN for social and search as applicable and match item IDs to on-site tagging. |
| [Reddit Ads · Product Catalog](https://business.reddithelp.com/articles/Knowledge/catalog-requirements) | `reddit` | `reddit` | CSV, TSV, XML | — | — | Product catalog with ISO prices and identifiers matching your Reddit events. |
| [Ringier Axel Springer](https://reklama.ringieraxelspringer.pl/en/asset/specyfikacje_product_feed_specification.pdf) | `ringier_axel_springer` | `ringier_axel_springer` | Google XML | — | — | Provide the Google Merchant RSS file and send tracking parameters separately for campaign setup. To show promotional prices, provide the lowest price from the previous 30 days as required by the campaign. |
| [Sanoma · Feed-based Display Advertising](https://media.sanoma.fi/en/tools-mediaplanning/material-instructions/digital-material-instructions/feed-based-advertising) | `sanoma` | `sanoma` | XML | — | — | Google-format RSS for Sanoma display campaigns. Use HTTPS images and short banner copy. |
| [Snapchat · Product Catalog](https://businesshelp.snapchat.com/s/article/product-catalog-specs?language=en_GB) | `snapchat` | `snapchat` | CSV, TSV, XML | — | — | Retail catalog for Dynamic Ads. Keep the item ID aligned with the Snap Pixel. |
| [Tanganica · Product Advertising](https://help.tanganica.com/en/articles/12473453-general-instructions) | `tanganica` | `tanganica` | XML | — | — | Google Shopping XML for the product feed used to build Tanganica campaigns. |
| [TikTok Catalog](https://ads.tiktok.com/resources/help/article/catalog-product-parameters) | `tiktok` | `tiktok` | CSV | — | — | TikTok Ads Manager catalog with SKU, pricing, availability and creative assets. |
| [VK Ads](https://www.target.my.com/en/help/general/ecomm/feed_catalog/ecomm_catalog_g_goods) | `vk_ads` | `vk_ads` | Google XML | — | — | In the Commercial Center, add a product catalog using the Google specification. Keep descriptions within 256 characters and match product IDs to catalog events. |
| [X · Shopping Manager](https://help.x.com/en/business-and-advertising/shopping-specs) | `x_shopping` | `x_shopping` | CSV | — | — | Retail CSV for Shopping Manager and Dynamic Product Ads. |
| [Yandex Direct](https://yandex.com/support/direct/en/feeds/requirements-other-product) | `yandex_direct` | `yandex_direct` | Google XML | — | — | Add the Google Shopping RSS file or URL as a product sales feed. Use direct image URLs and keep each item ID the same wherever the product appears in your feeds. |

### Affiliate networks · 13

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Addrevenue](https://addrevenue.io/en/blog/advertiser/this-is-how-you-set-up-your-product-feed) | `addrevenue` | `addrevenue` | Google XML | — | — | Paste the hosted Google Shopping XML URL under Products &gt; Product feed. Use a separate feed for each language and currency you publish. |
| [Admitad](https://support.mitgo.com/hc/en-us/articles/33311956438546-Product-feed-what-it-is-and-how-to-upload-it-to-affiliate-program) | `admitad` | `admitad` | Google XML | — | — | Share the Google Merchant XML URL with your Admitad contact. Supply the Google taxonomy category ID for each item and check the feed in your program settings. |
| [Adtraction](https://adtraction.com/fr/blog/affiliation-qu-est-ce-qu-un-flux-produits-et-comment-bien-le-gerer/) | `adtraction` | `adtraction` | Google XML | — | — | Provide the Google Shopping XML feed for your affiliate program. Ask your Adtraction contact to verify that the feed imports and the partner catalog has current prices and stock. |
| [AffFast](https://docs.afffast.com/docs/run-a-program/terms#product-feed) | `afffast` | `afffast` | Google XML | — | — | Edit your direct program and enter the public HTTPS feed URL. Supply a valid GTIN for each item and omit expired sale prices because AffFast does not read sale-price dates. |
| [Affilae](https://affilae.com/en/documentations/45353/) | `affilae` | `affilae` | Google XML | — | — | Add the public feed URL, select XML and UTF-8, and set XML Item to item. Confirm that each partnership receives a tracked feed URL. |
| [affilinode](https://affilinode.com/en/help/partnerprogramm-anlegen.html) | `affilinode` | `affilinode` | Google XML | — | — | Add a shop of the Own product feed type and enter the HTTPS XML URL. Use product URLs that already carry any affiliate tracking required by your program. |
| [Affilyflow](https://www.affilyflow.com/en/docs/store/products-and-feed) | `affilyflow` | `affilyflow` | Google XML | — | — | Under Program &gt; Products, enter the Google Shopping XML URL and select Sync now to check the imported products. Keep the feed within 40 MB. |
| [Affise](https://help-center.affise.com/en/articles/9423944-add-product-feed) | `affise` | `affise` | Google XML | — | — | Go to Tools &gt; Product feeds and create a feed with Retrieve from a website. Enter the XML URL, identify the item element, and map the imported fields before attaching the feed to an offer. |
| [CJ](https://developers.cj.com/docs/data-imports/product-feeds) | `cj` | `cj_direct` | Google XML | — | — | Register a Shopping (Google Format) feed under Campaigns &gt; Ad Assets &gt; Product Feeds. Test the import first and provide the brand and either GTIN or MPN for new products with identifiers. |
| [Commission Factory](https://help.commissionfactory.com/how-to-upload-and-map-a-new-datafeed-advertisers) | `commission_factory` | `commission_factory` | Google XML | — | — | Add a data feed in the advertiser dashboard and choose the scheduled URL option. Paste the Google Shopping XML URL, confirm the field matches, and review the import summary. |
| [impact.com · Google-format retail catalog](https://help.impact.com/brand/what-would-you-like-to-learn-about/platform-features/product-catalogs/file-formats-for-product-catalogs) | `impact` | `impact_google` | XML | — | — | RSS product catalog for brands using the Google Merchant Center format in impact.com. |
| [TradeTracker](https://tradetracker.com/ae/knowledge-centre/gdpr/) | `tradetracker` | `tradetracker` | Google XML | — | — | Provide your Google Shopping XML URL as a product feed for the advertiser campaign. Keep the feed current so affiliates receive up-to-date offers. |
| [Webgains](https://knowledgehub.webgains.com/home/product-feed) | `webgains` | `webgains` | Google XML | — | — | Add a hosted Google Shopping XML feed on the advertiser platform. Map a Google product category for every offer and check the feed validation report. |

### Social commerce · 11

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Bambuser](https://knowledge.bambuser.com/get-started-bambuser/product-feed) | `bambuser` | `bambuser` | Google XML | — | — | In BamHub, go to Settings &gt; Integration &gt; Product Feed and add a Public Feed URL. Review the field mapping and product preview before adding items to a shoppable video or live show. |
| [Candid · Shoppable UGC](https://support.getcandid.com/support/solutions/articles/5000015105-product-feeds-connecting-your-e-commerce-catalog) | `candid` | `candid` | XML, CSV, TSV | — | — | Google-format catalog for mapping shoppable media to stable product IDs. |
| [Cevoid](https://docs.cevoid.com/integrations/ecommerce/product-feeds) | `cevoid` | `cevoid` | Google XML | — | — | In a workspace configured with Other, edit a market under Products and markets, add the XML URL, and map the product fields. Map item group IDs to keep variant tags and reviews together. |
| [EmbedSocial](https://embedsocial.com/docs/social-commerce/product-catalogs/) | `embedsocial` | `embedsocial` | Google XML | — | — | In Product catalogs, import the XML file or paste its URL and select the catalog locale. Check that products appear in the Links tab of the shoppable widget editor. |
| [Flowbox](https://kb.getflowbox.com/en/article/product-feeds-in-flowbox) | `flowbox` | `flowbox` | Google XML | — | — | In Visual marketing &gt; Products, choose Import Products and supply the XML URL and catalog locale. Map GTIN and MPN when using the catalog for Ratings & Reviews. |
| [iPaper](https://help.ipaper.io/en/articles/10191074-best-practices-for-product-data-files-and-feeds) | `ipaper` | `ipaper` | Google XML | — | — | Use the Google product feed as the data source for Enrichment Automation. Match product identifiers to the values printed in the flipbook and check that the right products are linked. |
| [Nosto Visual UGC](https://docs.nosto.com/ugc/commerce/product-feeds) | `nosto` | `nosto` | Meta XML | — | — | In a UGC-only account, open UGC Settings &gt; Product Feed and add the public XML URL. Limit IDs to 50 characters, descriptions to 1,250, and product and image URLs to 250. |
| [Pin Data Connect · Store Catalog](https://pindataconnect.com/help/connect-a-product-feed) | `pin_data_connect` | `pin_data_connect` | XML | — | — | Google-format RSS for the store product catalog connector. |
| [Pinterest Retail](https://help.pinterest.com/en/business/article/before-you-get-started-with-catalogs) | `pinterest` | `pinterest` | CSV, XML, TSV | — | — | Retail catalog data for Product Pins, with optional variant names and values. |
| [Publitas](https://support.publitas.com/setting-up-your-product-feed) | `publitas` | `publitas` | Google XML | — | — | Open the Group menu &gt; Product feeds and add the hosted RSS URL. Run the first import and look up a known SKU in the publication editor before adding product annotations. |
| [Storyly](https://docs.storyly.io/docs/shoppable-stories-with-product-catalog) | `storyly` | `storyly` | Google XML | — | — | Open Settings &gt; Data Management and choose New Feed in Products. Paste the Google XML URL and map the feed fields before selecting the catalog in the shoppable story editor. |

### Creative tools · 8

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Adflow](https://support.adflow.io/en/articles/5745010-what-are-the-requirements-for-a-product-feed) | `adflow` | `adflow` | Google XML | — | — | Connect the hosted Google Shopping RSS URL as the source for your formatted product images. Adflow checks the source daily for changes. |
| [Adly](https://getadly.com/workflows/design-meta-catalog-images-from-product-feed.html) | `adly` | `adly` | Meta XML | — | — | In Brand Power &gt; Catalog Studio, paste the public XML URL. Check the imported item count and detected fields before binding them to a design template. |
| [Bannerwise](https://help.bannerwise.io/en/articles/3058767-how-to-upload-a-dynamic-xml-feed-for-google-ads-in-bannerwise) | `bannerwise` | `bannerwise` | Google XML | — | — | Add a dynamic feed, select Google Ads and Retail, and paste the same XML source URL used by your Google Ads campaign. Set the currency format and map the feed fields. |
| [Confect · Product Data Source](https://academy.confect.io/articles/data-source-integrations/data-source-requirements) | `confect` | `confect` | XML, CSV | — | — | Retail assets for Confect catalog ad creative. Map a product image for every item. |
| [Cropink](https://help.cropink.com/data-source/connect-a-data-source/) | `cropink` | `cropink` | Google XML | — | — | Choose Connect Data Source &gt; Product feed file and enter the Google Shopping RSS URL. Check the imported product and image counts before applying a design. |
| [Emberfeed](https://emberfeed.com/xml-feed-editor) | `emberfeed` | `emberfeed` | Google XML | — | — | Import the hosted RSS catalog into Emberfeed. Bind product fields to your image template, preview the rendered items, and publish the generated feed URL for your ad catalog. |
| [FeedForce](https://feedforce.co/faq/) | `feedforce` | `feedforce` | Google XML | — | — | Connect the hosted product XML URL as the source for your catalog ads. Check the imported items, apply a branded creative template, and preview placement-specific results. |
| [Hunch](https://www.hunchads.com/blog/ad-localization-complete-guide) | `hunch` | `hunch` | Google XML | — | — | Create a Hunch Catalog and paste the Google Shopping XML URL in its Input section. Match the sync schedule to the source refresh and check product fields in Feed Mapper. |

### Product reviews · 4

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Bazaarvoice](https://docs.bazaarvoice.com/articles/ratings-reviews/google-product-feed/) | `bazaarvoice` | `bazaarvoice` | Google TSV | — | — | Send a full default-locale TSV to the dedicated Google product feed SFTP endpoint. Review ingestion in Catalog &gt; Feeds before uploading localized feeds with matching IDs. |
| [PowerReviews](https://community.syndigo.com/kb/PowerReviews_FeatureDocumentation/product-data-options--considerations/20615) | `powerreviews` | `powerreviews` | Google XML | — | — | Provide the Google Merchant XML to your PowerReviews onboarding team for mapping and parsing approval. Ask them to verify that the resulting catalog IDs match the products used by your review integration. |
| [REVIEWS.io](https://support.reviews.io/en/articles/9185027-product-review-setup) | `reviews_io` | `reviews_io` | Google XML | — | — | Under Collection &gt; Product Catalogue, open Setup Product Feed and add the XML URL. Check that catalog SKUs match review data exactly, and include GTIN and MPN for Google Shopping review matching. |
| [Shopper Approved](https://help.shopperapproved.com/en/articles/2865700-product-feeds-explained) | `shopper_approved` | `shopper_approved` | Google XML | — | — | Upload the XML under Setup &gt; Product Integration and ask support to confirm the mapping. Include child SKUs, parent IDs where applicable, and identifiers matching your Merchant Center products. |

### Store search · 14

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [DoNotName](https://help.donotname.com/help/shop-search-plugin) | `donotname` | `donotname` | Google XML | — | — | Install Shop search in the dashboard and choose a product feed as the catalog source. Enter the Google Merchant XML URL, click Connect and read the catalogue, and check the progress under Shop. |
| [Doofinder](https://support.doofinder.com/managing-data/the-product-data-feed) | `doofinder` | `doofinder` | Google XML | — | — | Add the XML URL to a product index data source and request indexing. Keep each product ID and all the information for that item together in one feed. |
| [Findloom](https://findloom.com/product/data-pipeline) | `findloom` | `findloom` | Google XML | — | — | Add the Google Shopping XML URL to the search domain and set the import schedule. Review the detected field mappings and category hierarchy after the first sync. |
| [Fyndle](https://fyndle.nl/en/docs/magento) | `fyndle` | `fyndle` | Google XML | — | — | Add a domain in the Fyndle dashboard, choose URL feed, and paste a publicly reachable HTTPS XML URL. Use Test feed before installing the search script. |
| [Gazelle Search](https://gazellesearch.com/docs) | `gazelle_search` | `gazelle_search` | Google XML | — | — | Set the XML feed URL in the dashboard. Use product type for search categories and item group IDs to group variant records. |
| [Grumeria](https://grumeria.com/wiki/product-feeds) | `grumeria` | `grumeria` | Google XML | — | — | Add your public HTTPS product feed in the catalog setup and review the mapped fields. Create a separate catalog for each product language and currency. |
| [Indexa](https://indexa.digital/doc) | `indexa` | `indexa` | Google XML | — | — | In Data sources, open Feeds, add the Google Merchant XML URL, and select its language. Wait for products to load before testing a query for a known SKU. |
| [Koral](https://koral.nu/docs/image-search/) | `koral` | `koral` | Google XML | — | — | Connect your Google Shopping feed to the catalog used by the Image Search widget. Keep product image URLs reachable and test with an image from a known product after indexing. |
| [Luigi's Box](https://www.luigisbox.com/implementation/self-service/) | `luigis_box` | `luigis_box` | Google XML | — | — | During self-service setup, supply a Google Merchant feed. Review the automatically detected attributes and provide a category feed if you need category results with landing pages. |
| [Motive · Commerce Search](https://docs.motive.co/installing-motive/feed-schema-reference.html) | `motive` | `motive` | XML | — | — | Merchant Center RSS for the Motive catalog wizard. Define the companion schema in Motive. |
| [SearchX](https://searchxengine.ai/en/blog/how-to-set-up-ecommerce-search-in-5-minutes) | `searchx` | `searchx` | Google XML | — | — | Paste the hosted XML URL into SearchX and select the Google Merchant feed type. Preview the indexed products before installing the search script. |
| [seQura SmartSearch](https://docs.sequra.com/docs/product-catalog-for-smartsearch) | `sequra` | `sequra` | Google XML | — | — | In the seQura catalog portal, upload the Google XML or enter its HTTPS URL. Include the active catalog and public HTTPS images, and refresh the source at least daily. |
| [SoloSearch](https://solosearch.app/docs) | `solosearch` | `solosearch` | Google XML | — | — | Add a feed with the Google Shopping XML URL, then configure its feed fields and run an index update. Review the search fields before previewing the widget. |
| [SuggestAPI · Shopping Catalog Import](https://www.suggestapi.com/docs/console/import-a-catalog/) | `suggestapi` | `suggestapi` | CSV | — | — | Google Shopping CSV for importing products into a search index. |

### Recommendations · 4

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Adobe Target Recommendations](https://experienceleague.adobe.com/en/docs/target/using/recommendations/entities/feeds) | `adobe_target` | `adobe_target` | Google TSV | — | — | In Recommendations, create a feed with the Google Product Feed source and enter the TSV URL. Make sure the host accepts POST requests and review the import status after activation. |
| [Personyze](https://wiki.personyze.com/knowledgebase/uploading-feeds-and-data-files/) | `personyze` | `personyze` | Google TSV | — | — | Add a URL feed for the product catalog and point it to your Google Shopping TSV. Confirm the column mapping and use greater-than separators for nested categories. |
| [Recombee · Google Merchant Catalog](https://docs.recombee.com/catalog_feeds/google-merchant-feed) | `recombee` | `recombee` | XML, CSV, TSV | — | — | Google-format product catalog for the Recombee recommendation engine. |
| [Reevix](https://docs.reevix.ai/catalog) | `reevix` | `reevix` | Google XML | — | — | Add a source in Product Catalog, enter the URL, and choose Google Shopping XML. Enable Auto-sync and check that the feed status reports a successful sync. |

### Shopping assistants · 25

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [AgenticCart](https://www.agenticcart.ai/docs/google-merchant) | `agenticcart` | `agenticcart` | Google XML | — | — | Under Store settings, choose Connect a store and select Google Merchant Center. Enter your store domain and public XML URL, verify the domain, and check the imported catalog. |
| [AIPROCESSIA](https://aiprocessia.com/en/ai-shopping-assistant/) | `aiprocessia` | `aiprocessia` | Google XML | — | — | Connect a catalog feed from the assistant panel using your Google Shopping XML URL. Test a product question and confirm the displayed link, image, and price. |
| [Amio](https://docs.amio.io/guides/product-feeds/) | `amio` | `amio` | Google XML | — | — | Add the XML URL as a source in the chatbot knowledge base. Serve a pre-generated file without a login and check whether Amio finds a known product after indexing. |
| [AskBruxy](https://askbruxy.com/en/for-webshops) | `askbruxy` | `askbruxy` | Google XML | — | — | Enable the Webshop module in the customer portal and enter the Google Merchant XML URL. Check the imported count against the 150,000-product limit before testing product cards. |
| [ChatAxon](https://chataxon.com/developers) | `chataxon` | `chataxon` | Google XML | — | — | Open Product Feed Integration in Store Settings and paste the public Google Merchant XML URL. Run Test Feed to confirm the format and product count before saving. |
| [ChatLab](https://www.chatlab.com/help/integration-with-xml-feed/) | `chatlab` | `chatlab` | Google XML | — | — | Connect the Feed XML integration, enter the HTTPS URL, and select the catalog language. Run Test feed and keep the default Google Merchant field mapping. |
| [CHBT](https://chbt.io/en/solutions/internet-magazin) | `chbt` | `chbt` | Google XML | — | — | Open Marketplaces, select Online store, and provide a permanent XML feed URL. Use Update now and check that a product card shows the expected stock status and product link. |
| [Chooza](https://chooza.io/docs/connecting-your-products) | `chooza` | `chooza` | Google XML | — | — | Add the Google Merchant XML link as a product source or upload the XML file. Check the imported catalog and choose a scheduled refresh when using a link. |
| [Clueless](https://www.clueless.chat/docs) | `clueless` | `clueless` | Google XML | — | — | Open Product Feed under Catalog in Merchant Admin, paste the XML URL, and choose the default currency. Check the first ingestion and use the final product page URLs to support storefront navigation. |
| [Diverge](https://docs.askdiverge.ai/guides/product-feed) | `diverge` | `diverge` | Google XML | — | — | Provide Diverge with a stable catalog URL and the expected update frequency. Share separate market feeds when prices, currencies, product links, or availability differ. |
| [Hooky](https://heyhooky.com/en/blog/ai-chatbot-product-catalog/) | `hooky` | `hooky` | Google XML | — | — | Open AI agent for your site in the Hooky dashboard and provide the Google Merchant feed. Keep the catalog within 5 MB and 2,000 products and verify the imported count. |
| [iAdvize](https://help.iadvize.com/hc/en-gb/articles/24107541342482-The-Google-Shopping-XML-file-for-your-product-catalog) | `iadvize` | `iadvize` | Google XML | — | — | Create a Google Shopping knowledge source with an HTTPS XML URL. Run the feed check and confirm every item has an ID and other mapped fields meet the completion threshold. |
| [Informio](https://informio.eu/en/integrations) | `informio` | `informio` | Google XML | — | — | Connect the Google Merchant feed as an assistant knowledge source. Use stable product IDs so scheduled imports update existing prices and availability. |
| [Kanbu.ai](https://kanbu.ai/en/docs/response-customization/agent-types/e-commerce-agent) | `kanbu` | `kanbu` | Google XML | — | — | Set the agent type to E-commerce, then upload the Google Merchant XML from the Feed menu. Test a product query and check that the reply links to the correct product. |
| [Keliqo](https://wordpress.org/plugins/keliqo/) | `keliqo` | `keliqo` | Google XML | — | — | Paste the Google Merchant XML URL in Catalog in the Keliqo portal. Use Refresh now to verify the import, which supports up to 200,000 items or 195 MB. |
| [Looma](https://docs.looma.chat/help/getting-started) | `looma` | `looma` | Google XML | — | — | In Data Source, select Google Merchant Feed and paste the XML URL. Check the product preview before you install the chat or search widget. |
| [Mikabot](https://mikabot.chat/support/connect-a-product-feed) | `mikabot` | `mikabot` | Google XML | — | — | In Ecommerce, open Product feeds, choose Add New Feed, and select Google Shopping Feed. Paste the public URL, choose its language, save the feed, and click Import. |
| [Molin AI](https://molin.ai/integrations/shoptet) | `molin` | `molin` | Google XML | — | — | Paste your Google Shopping XML URL into the product feed connection in Molin. Test whether the assistant recommends a known item and sends shoppers to its product page. |
| [Puhera](https://puhera.com/blog/google-merchant-feed-chatbot-product-catalog) | `puhera` | `puhera` | Google XML | — | — | Connect the Google Merchant product feed to the chatbot knowledge base. After the initial sync, ask about the price or availability of a known item and check the cited product details. |
| [QuickPick.ai](https://quickpick.ai/business/product-data) | `quickpick` | `quickpick` | Google XML | — | — | Connect your Google Shopping XML URL, run Sync now, and open the feed health panel in Settings. Review the coverage of descriptions and product attributes. |
| [Sleak](https://www.sleak.chat/blog/xml-feed-databron) | `sleak` | `sleak` | Google XML | — | — | Connect the Google Shopping XML in the Sleak dashboard as a chatbot data source. Pick the product fields to synchronize and test the displayed product information. |
| [Smartsupp · Mira AI Catalog](https://help.smartsupp.com/en/articles/12647651-how-to-export-product-feeds-from-various-e-commerce-platforms-for-miraai-shopping-assistant) | `smartsupp` | `smartsupp` | XML | — | — | Google Merchant RSS for the Mira AI Shopping Assistant. Map a product type for every item. |
| [Text · AI Agent Product Directory](https://www.text.com/help/connect-product-catalog/) | `text_ai` | `text_ai` | XML | — | — | Google-format RSS for the Recommend products skill. |
| [UPLIFY Chat](https://chat.uplify.agency/en/about) | `uplify_chat` | `uplify_chat` | Google XML | — | — | Connect a public Google Merchant XML URL in the UPLIFY Chat workspace. Before installing the widget, check feed health and verify that a sample product has the current price and stock status. |
| [WebChatAgent](https://docs.webchatagent.com/chatbot/data-sources) | `webchatagent` | `webchatagent` | Google XML | — | — | Connect the product feed under the assistant knowledge sources and verify the preselected Google Shopping fields. Use a URL that needs no login and serves a file no larger than 50 MB. |

### Email and customer engagement · 19

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Ecomail](https://support.ecomail.cz/cs/articles/2304153-pouziti-zbozovych-feedu-pro-tvorbu-sablony) | `ecomail` | `ecomail` | Google XML | — | — | Open More &gt; Product Feeds, select Google Merchant, and paste the XML URL. After the feed syncs, use a Product block in the email template editor to preview the imported items. |
| [edrone](https://help.edrone.me/en/articles/8715817-product-feed-import-mechanism-description) | `edrone` | `edrone` | Google XML | — | — | Add the public XML URL under Products &gt; Feed. Match product IDs to order and add-to-cart events so the import can verify catalog coverage. |
| [Emailkampane.cz](https://podpora.emailkampane.cz/cs/podpora/blog/integrace-produktovych-xml-feedu-zbozi-cz-heureka-cz-a-google-nakupy/) | `emailkampane` | `emailkampane` | Google XML | — | — | Open the XML tool in Easy Editor, add the Google Shopping feed URL, and select items from the loaded catalog to insert into the email. |
| [GetResponse](https://www.getresponse.com/help/how-can-i-upload-my-product-data-to-getresponse.html) | `getresponse` | `getresponse` | Google XML | — | — | Open Integrations and API &gt; Product feeds. Add the XML URL, select the GetResponse store, and choose a recurring import schedule to keep its product data current. |
| [Klaviyo · Custom Product Catalog](https://developers.klaviyo.com/en/docs/guide_to_syncing_a_custom_catalog_feed_to_klaviyo) | `klaviyo` | `klaviyo` | XML | — | — | Flat XML items for a custom Klaviyo catalog source and product recommendations. |
| [Leadhub](https://pomoc.leadhub.co/article/569-integracja-bsshop) | `leadhub` | `leadhub` | Google XML | — | — | Paste the RSS 2.0 product feed URL during store setup. After the import, check prices and product links in an email product template. |
| [Mailkit](https://www.mailkit.com/resources/documentation/account-management/data-sources) | `mailkit` | `mailkit` | Google XML | — | — | Create an SQL data source, choose Google Merchant Feed as the source format, and enter the XML URL. Set a refresh schedule before using the source in a product template. |
| [Manago AI](https://help.manago.ai/en/product-catalogs) | `manago_ai` | `manago_ai` | Google XML | — | — | Create an XML Product Feed, assign a store Location, and test the public URL. Map the Google fields in XML transformation, then use the same Location in cart and purchase events. |
| [Positive User (User.com)](https://apidocs.user.com/guides/ecommerce-integration/product-feed) | `positive_user` | `positive_user` | Google XML | — | — | Configure the XML feed URL in the product catalog integration and run the first sync. Use the same product IDs in e-commerce events and confirm that the products appear in the catalog. |
| [Poštárna](https://www.postarna.cz/napojeni-e-shopu) | `postarna` | `postarna` | Google XML | — | — | Add the Google Merchant XML URL when connecting the store and keep the feed within 20 MB. After syncing, look up a known product in the email editor to check the import. |
| [Pushwoosh](https://docs.pushwoosh.com/product/content/product-catalog) | `pushwoosh` | `pushwoosh` | Google XML | — | — | Open Content &gt; Product Catalog and choose Connect feed. Enter the URL, run Check feed, and choose Connect & sync after the preview shows products. |
| [QuarticOn](https://help.quarticon.com/implementation-of-the-xml-feed-to-the-catalogue-in-the-quarticon-panel/) | `quarticon` | `quarticon` | Google XML | — | — | Ask QuarticOn to verify the feed, then register its XML URL under Settings &gt; Product feed. Check Catalog status before using products in automated campaigns. |
| [Retail Rocket](https://docs.retailrocket.ru/docs/retailrocket-guides/product-database/google-merchant-feed/google-feed/) | `retail_rocket` | `retail_rocket` | Google XML | — | — | Add the hosted Google Merchant XML URL in the Retail Rocket account settings. Include a product category path, limit descriptions to 200 characters, and verify that the feed URL can be reached. |
| [RevenueHunt](https://docs.revenuehunt.com/how-to-guides/add-products-gpf/) | `revenuehunt` | `revenuehunt` | Google XML | — | — | In the standalone quiz app, open the Success Checklist and activate Google Product Feed. Paste a public source URL ending in .xml, then check the catalog before assigning quiz results. |
| [Sailthru](https://products.zetaglobal.com/sailthru/Content/integrations/google-product-sync/product-sync.html) | `sailthru` | `sailthru` | Google XML | — | — | Open Content &gt; Product Sync, create a uniquely named source, and enter the Google XML URL. Check its status and last refresh before using the products in a campaign. |
| [Synerise](https://hub.synerise.com/docs/ai-hub/item-feed/google-merchant-feed/) | `synerise` | `synerise` | Google XML | — | — | Set the XML URL as the item feed when configuring the AI engine. Supply the product type as a category path and use IDs consistent with product views and transactions. |
| [UX Rocket](https://uxrocket.ru/docs/product_feed?lang=en) | `ux_rocket` | `ux_rocket` | Google TSV | — | — | In Account Settings &gt; Data Upload &gt; Product Feed, create a catalog and select Google Feed (CSV / TSV). Upload the TSV or enter its URL for scheduled sync, then review the import results. |
| [Yespo](https://docs.yespo.io/docs/importing-product-feed) | `yespo` | `yespo` | Google XML | — | — | Open Product Catalog and add the XML URL and feed language. Include Google category and product type, then review the first sync for errors before enabling recommendations. |
| [Zeta Selligent](https://products.zetaglobal.com/selligent/EN/Content/Recommendations/ProductCatalog.htm) | `zeta_selligent` | `zeta_selligent` | Google XML | — | — | Provide a publicly accessible Google Shopping XML file for the Recommendations catalog. Confirm the field mapping and use the same product identifier in your tracking and feed. |

### Price monitoring · 3

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [NetRadar](https://netradar.io/en/support/getting-started/feed-import) | `netradar` | `netradar` | Google XML | — | — | Set the XML feed path in import settings and save it. Review the field associations, product URL and reference used for tracking before starting monitoring. |
| [Pricefy](https://www.pricefy.io/integrations) | `pricefy` | `pricefy` | Google XML | — | — | Choose the Shopping feed URL or file uploader in integrations. Inspect the matched product records and store currency before turning on price monitoring. |
| [PriceTweakers](https://pricetweakers.ai/en/product-feed-requirements) | `pricetweakers` | `pricetweakers` | Google XML | — | — | Connect the Google XML source to price monitoring. Include EANs and distinguish variants in names. This source excludes private purchase costs. |

### Catalog analytics · 3

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [CrunchJunkie](https://crunchjunkie.io/docs/ai-shopping-visibility) | `crunchjunkie` | `crunchjunkie` | Google XML | — | — | Use Product feed on the Shopping tab and select Google Shopping XML. Review completeness of product identifiers and data used for AI shopping visibility. |
| [Productrise](https://productrise.app/changelog) | `productrise` | `productrise` | Google XML | — | — | Paste the Google Shopping XML feed URL into the product import. Inspect the initial catalog audit for missing values before applying any optimization. |
| [Semly](https://help.semly.ai/en/articles/17-how-to-add-products-or-a-google-shopping-xml-file) | `semly` | `semly` | Google XML | — | — | Add a Google Shopping XML file to the product project. Check category and identifier coverage before measuring product visibility. |

### Catalog management · 2

| Guide | Destination code | Template | Format | Currency | Shipping | Setup |
| --- | --- | --- | --- | --- | --- | --- |
| [Ranketta](https://docs.ranketta.com/en/shopping/feed-sources) | `ranketta` | `ranketta` | Google XML | — | — | Add an inbound Google Merchant source under Shopping and verify its scheduled sync under My Products. Use the matching source format on the output channel. |
| [SKULayer](https://skulayer.com/) | `skulayer` | `skulayer` | Google XML | — | — | Connect the shop as a feed URL and select Shopping RSS. Verify a refreshed product and review the store’s rules before publishing the processed source. |
