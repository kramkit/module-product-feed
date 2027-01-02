# Changelog

## 2.6.1-rc.1

Feed commands accept local definition files up to 4 MiB and listing request batches up to 64 KiB. Larger inputs stop before JSON decoding.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 2.6.0 · 2026-12-25

- Added [authenticated REST operations](docs/Api.md) and [progress and stop controls](docs/Performance.md) for individual exports. Publication checks the cancellation flag under a database lock before switching files.
- Added [background title and description suggestions](docs/Optimization.md) with local processing or opt-in OpenAI, saved progress and selective approval. Approved copy stays separate from imported rows.
- Added deployment-scoped [outcome emails](docs/Notifications.md), with separate settings for each profile and store.
- Added [weekly attribution insights](docs/Insights.md) with optional Admin inbox alerts. Added [explicit FTPS](docs/Ftps.md) with certificate checks and a staging file.
- Added an opt-in [Google inventory workflow](docs/Inventory.md) with single-offer confirmation and readback plus a [reviewed promotions file](docs/Promotions.md) for supported public cart price rules.
- Added profile-specific maximum image dimensions through the Magento product image cache and configured transformation URLs for primary and gallery images.
- Reused validated output fields across audit and serialization. Cached one active custom layout and skipped empty mapping expressions. Added repeatable catalog and generated-stream measurements.
- Back up the database and apply the two new optimization tables. Check the Magento Webapi, Email and SalesRule dependencies, regenerate factories, proxies and interceptors, deploy Admin assets, and refresh configuration, layout and web service caches. Limit REST roles and enable external integrations only after testing on staging.

## 2.5.0 · 2026-12-25

- Added [listing creation](docs/Listings.md) for Amazon US, eBay, Walmart US, Allegro and Kaufland. The 402 templates include five creation profiles and five separate profiles for ongoing price and stock updates. The direct file directory remains at 215 destinations.
- Added an Admin permission, reviewed seller commands, batch CLI selection, receipt history and optional read-only polling. A fresh Magento eligibility and content check guards each seller write. A verified creation can supply its seller reference to a matching price and stock profile.
- Added five-field cron scheduling in the profile's time zone, optional [Apache Parquet export](docs/Parquet.md) and opt-in [copy drafts](docs/Copy.md) based on approved facts.
- Back up the database and apply the declarative schema update for the listing journal before enabling the new code. Install the JSON Schema dependency from the manifest, refresh generated classes and Admin assets, and clean configuration and layout caches. Verify seller credentials and start with creation and automatic delivery disabled.

## 2.4.0 · 2026-12-25

- Added five [marketplace API profiles](docs/Marketplaces.md) for price and quantity on existing listings. The library now has 397 templates. The direct file directory remains at 215 destinations. The API profiles require separate account configuration.
- Added an optional website salable quantity limit that checks managed stock again before sending a marketplace update.
- Added offline plans, single-SKU trials, remote verification, pending operation tracking, partial-failure handling and a read-only publication pilot.
- Added [opt-in attribution](docs/Attribution.md) for signed links, consented clicks and matching order items. Reports account for cancellations, refunds, missing cost and measured spend, including optional read-only Meta Ads spend.
- Added [automatic corrections](docs/Repair.md), repeat validation and a single guarded Google resubmission for configured price or availability issues. Optimized channel validation and XML writing.
- Apply the declarative schema update before enabling the new code. Upgrading from 2.3 adds two attribution tables, three nullable sales order columns and one order index. Refresh generated classes, storefront and Admin assets, configuration and layout caches. New features default to off. Publish a fresh full snapshot before enabling delivery.

## 2.3.0 · 2026-12-25

- Added 182 receiving services, bringing the [direct directory](docs/Destinations.md) to 215 across 15 categories. The library has 224 primary layouts, 95 assortments, 24 supplemental files, 45 handoffs and four custom exports. The direct count excludes regional duplicates, assortments, updates and handoffs.
- Added native Axon variant CSV with UTC promotion dates, EasyPlatform numeric-price XML, and local comparison files for Compari.ro, Nabava.net and Pricemania.sk. Introduced per-service stock, identifier, measurement and currency checks, nested delivery amounts, and classic RSS field placement.
- Added primary destination grouping by default, category and currency search, receiver guide links, extended comparison CSV output and the `kramkit:feed destinations` CLI operation. Existing profiles and manual review settings remain unchanged. The CJ and Kelkoo handoff profiles keep their existing codes.
- Added local acceptance and rejection tests for every preset and specific checks for corrupted delivery groups, incorrect catalog namespaces, duplicate case-insensitive IDs and invalid promotion windows. No database migration is required.

## 2.2.0 · 2026-12-25

- Expanded the [library](docs/Library.md) to 210 templates with 24 new standard layouts, 95 specialized assortments, 21 new supplemental sources and 17 new handoffs. Search, compare the same sample, inspect blocking fields and download CSV results.
- Added GLAMI variant parameters, Zboží.cz XML, new retail catalogs, stricter assortment checks and product, parcel, handling, shipping, returns and cost mappings.
- Added local integration diagnostics in Admin and CLI, explicit Google and Meta read probes and an optional synthetic OpenAI check.
- Added local Google taxonomy review, resumable category suggestions and optional OpenAI tie-breaking. Existing categories remain unchanged.
- Aligned the publication snapshot and file for destinations using one effective selling price. Added Google API serialization for measurement and fulfillment attributes.

### Upgrade from 2.1.0

No table changes are required. Refresh the module files, generated classes, Admin static resources and configuration and layout caches. Review the first change report before delivery. A single-price file previously recorded at its regular price can show a correction for an active discount. Verify supplemental sources against the intended primary feed. Connection probes and AI requests remain opt-in.

## 2.1.0 · 2026-12-25

- Added a typed ChatGPT product discovery file and eleven affiliate and comparison catalog handoffs. The preset library now has 21 direct file layouts, 28 starter files and four custom exports.
- Added header import, CSV separator choices, store gallery images, actual sample files and streaming GZIP downloads.
- Added revisioned SKU supplements, local content suggestions and optional title ranking through OpenAI or a merchant-controlled service.
- Added campaign link tagging, stable assignment for title tests, and Admin and CLI reports with paired CTR and currency-specific ROAS.
- Added local weekday schedules, indexed price and stock refresh, per-field coverage thresholds and manual approval of verified files. A failed check preserves the current publication.

### Upgrade from 2.0.0

Check the added zlib, Magento Indexer and Inventory Catalog API dependencies. Refresh generated classes, configuration, layouts and static Admin assets using the normal deployment process. The database schema is unchanged. New behaviors start disabled on existing profiles. Save and generate a fresh full publication before enabling scheduled refresh. A profile export includes its supplemental data. Restrict access to exported files.

## 2.0.0 · 2026-12-25

- Added a visual mapping and category editor, sample-based variant suggestions, nested filters, transformations and unsaved preview.
- Added 41 presets, quoted TSV, JSON, JSON Lines, output layouts and file verification. See the [channel guide](docs/Channels.md) for the scope of each preset.
- Added comparison reports, strict publication, absolute volume and change limits, disk checkpoints, saved revisions, rollback and health monitoring.
- Added a storefront inspector, post-import audits, issue priorities based on sales and clicks, local guidance and optional event integrations.
- Added optional Google Merchant API and Meta Catalog workers, remote status and retries, plus HTTPS, SFTP and S3 delivery.

### Upgrade from 1.0.0

Install the new PHP dependencies before enabling workers. Deploy all three new tables with the normal Magento upgrade process. Profiles with a fixed new-condition fallback require confirmation before the next publication. An existing file remains available. The first comparison with a 1.0 snapshot uses counts. Generate and verify a fresh snapshot before connecting a remote account. Strict generation now blocks on any audit error.

## 1.0.0 · 2026-12-24

First local distribution for Magento Open Source.

- Added independent Google Shopping and Meta profiles, RSS XML and CSV output.
- Added active store selection, category and price filters, child and parent attribute fallbacks, exact value replacements and five custom labels.
- Added single-SKU and sample previews, validation, full catalog reports and configurable product diagnostics.
- Added manual runs, a cron queue, scheduled generation, coverage checks, retained history and revocable HTTPS delivery.
- Added Admin permissions, a JSON command line interface, example definitions and repeatable tests.

New installations start with no profiles and no public links. There is no earlier schema to migrate.
