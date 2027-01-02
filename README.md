# KramKit Product Feed & Catalog Audit

> [Guide](https://kramkit.com/extensions/product-feed/#guide-2.6.1-rc.1) · [Screenshots](https://kramkit.com/extensions/product-feed/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/product-feed/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=product-feed)

## 2.6.1-rc.1 · Staging release

Feed commands accept local definition files up to 4 MiB and listing request batches up to 64 KiB. Larger inputs stop before JSON decoding.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

**Version 2.6.0 · Magento 2 · MIT**

Build a store-view feed, preview one child SKU and check the exact changes before replacing a working publication. Local generation, validation and downloads work without a third-party account.

- Configure [email notifications](docs/Notifications.md) for publication outcomes, successful file uploads and terminal connection failures.
- [Control active exports](docs/Performance.md) in Admin or from the CLI. Use the [REST API](docs/Api.md) for bounded profile and template queries, previews, run status, publication checks and approved delivery.
- Prepare [background copy suggestions](docs/Optimization.md), review product changes side by side and approve selected SKUs. Review [weekly feed insights](docs/Insights.md) and opt into Magento inbox alerts for declines.
- Map child and parent attributes, review suggested variant mappings, browse the category tree and apply nested conditions and transformations. Save revisions and restore earlier settings.
- Browse [215 direct destinations](docs/Destinations.md). Filter to 133 shopping, advertising, affiliate and social commerce channels. The remaining 82 services use catalog data for search, engagement, creative work, reviews and operations. Many accept the same standard file. Each entry links to the receiver’s import instructions or merchant application.
- Search [402 feed templates](docs/Library.md) by destination, product range or field. Compare up to 12 mapped offers, see missing fields and download the comparison as CSV. The [catalog](docs/Templates.md) lists 343 direct layouts, 5 listing creation profiles, 5 marketplace price and stock profiles, 45 handoffs and 4 custom exports in XML, CSV, TSV, JSON and JSON Lines.
- Prepare [Google promotions](docs/Promotions.md) from eligible cart price rules and [manage Google local or regional inventory](docs/Inventory.md) from a verified publication. Review one exact SKU and destination before any write.
- Generate files for [advertising and recommendation services](docs/RetailFiles.md) and [comparison shopping sites](docs/MarketFiles.md). Review [channel requirements](docs/Channels.md) before delivery.
- [Check integration readiness](docs/Diagnostics.md) locally or request an explicit provider probe. [Review product categories](docs/Classification.md) using a local Google taxonomy, with optional OpenAI selection among ambiguous candidates.
- Export ChatGPT discovery JSON Lines, prepare [affiliate handoffs](docs/Partners.md) or [import column names](docs/Columns.md) from a recipient’s sample. Preview actual file syntax, select a maximum image edge, include gallery images and download GZIP files.
- Join [supplemental data](docs/Enrichment.md) by SKU and review local, OpenAI or merchant-service title suggestions. Apply fixes to one profile without changing the Magento catalog.
- [Create and verify seller listings](docs/Listings.md) on Amazon US, eBay, Walmart US, Allegro and Kaufland. Approve a publication, review each seller operation and follow its receipt through readback. Pass verified seller identifiers to a separate price and stock profile.
- Export the current approved snapshot to [Apache Parquet](docs/Parquet.md) with optional local PyArrow. Prepare [title and description drafts](docs/Copy.md) from approved facts with explicit OpenAI opt-in.
- Update price and inventory on existing listings through [five marketplace APIs](docs/Marketplaces.md). Start with a read-only plan, restrict the trial to a single SKU and check the returned price and stock.
- Enable [consented sales attribution](docs/Attribution.md) to measure clicks, orders, net merchandise revenue and gross profit. Retrieve Meta Ads spend for a configured campaign or enter measured costs for ROAS.
- Opt into [export repairs](docs/Repair.md) and inspect every correction. Run the [publication pilot](docs/Pilot.md) before connecting a store.
- Tag links, run [title experiments](docs/Campaigns.md) and compare click-through rates and return on ad spend from aggregate metrics in Admin or CLI.
- Choose a five-field cron expression, fixed intervals or local publication times by weekday, enforce valid-field coverage and require approval before release. Automatic profiles can opt into [indexed price and stock refresh](docs/Refresh.md).
- Compare SKUs, effective prices, currencies and stock against the previous publication. Reject suspicious changes, verify the finished file and roll back a retained publication.
- Run [storefront checks](docs/Storefront.md), prioritize issues by sales and optionally include Google Merchant clicks. Monitor schedules and receive Magento Admin alerts.
- Enable [remote connections](docs/Connections.md) separately for Google Merchant API, Meta Catalog, HTTPS, [explicit FTPS](docs/Ftps.md), SFTP or S3. Credentials stay outside profile JSON. Remote product deletion requires an explicit SKU confirmation.

## Install on staging

Use the PHP version supported by the store. The package targets Magento Open Source 2.4.7 and later in the 2.4 line with MSI. See [Composer requirements](composer.json) and [test coverage](docs/Verification.md). KramKit Core is optional.

Back up staging and review pending database changes. Run Composer from the Magento root as the filesystem owner.

```sh
composer require kramkit/module-product-feed:2.6.1-rc.1
```

For a manual installation, extract the ZIP directly into `app/code/KramKit/ProductFeed` and check the required packages against the store lock file. Keep only one installed copy.

A fresh installation adds ten module tables. Version 2.6 adds copy jobs and suggestions. Verify Magento Webapi, Email and SalesRule and refresh generated classes and REST configuration before enabling the new endpoints. Version 2.5 adds a listing journal. Check the JSON Schema package required for Walmart item setup. Upgrading from 2.3 adds two attribution tables, three nullable order fields and an order lookup index. See the [upgrade instructions](CHANGELOG.md). Install PDO SQLite for private checkpoints and review the Composer dependencies before upgrading.
After installing through Composer or ZIP, enable the module and apply the Magento setup steps.

```sh
php bin/magento module:enable KramKit_ProductFeed
php bin/magento setup:upgrade
php bin/magento cache:clean config layout block_html
```

For production mode, include dependency injection compilation and static content deployment for each required locale.

```sh
php -d memory_limit=2G bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
```

## First feed

1. Grant the role the required Product Feeds and Catalog Audit permissions and sign in again.
2. Open **Catalog → Inventory → Product Feeds and Catalog Audit**. Enter a profile name and select an active store view.
3. Start with manual scheduling. Map identifiers and variant attributes, then preview a known SKU. Check currency, destination, image and selected options. Confirm the new condition fallback only after verifying that it applies.
4. Save the profile and choose **Queue audit**. With Magento cron running, the worker checks for work every minute. Review the issues, correct the catalog or mappings and repeat.
5. Choose **Queue generation**. Download the file from Run history. For manual approval, review the candidate and choose **Approve and publish**. Verify a sample in the intended channel before enabling a schedule or sharing a URL.

See the [visual builder guide](docs/Builder.md), [merchant handbook](docs/Handbook.md), [verification record](docs/Verification.md), [Google example](docs/examples/google.json), [Meta example](docs/examples/meta.json), [ChatGPT example](docs/examples/chatgpt.json) and [changelog](CHANGELOG.md).
