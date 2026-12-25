# Product Feed & Catalog Audit

**KramKit · Magento 2 · Merchant handbook · 2.6.0**

Start with one product you know well. Compare its preview with the public product page, run a complete audit, then decide which file to share. The module reads data from Magento. Corrections happen in your catalog or in a profile. No product record is changed by this extension.

Configure [email notifications](Notifications.md) by profile and store. Use [run controls](Performance.md) to inspect or stop an active export. For automated workflows see the [REST API](Api.md). Review [copy jobs](Optimization.md), [sales signals](Insights.md) and [explicit FTPS](Ftps.md) before enabling optional workers or delivery.

For Google Merchant Center, review [local and regional inventory](Inventory.md) separately from product updates. Use the [promotions exporter](Promotions.md) to check eligibility and select public cart rules before sharing a file.

## 1. Install and assign permissions

The package targets Magento Open Source 2.4.7 and later in the 2.4 line with Magento Inventory, the standard price index and URL rewrites. The tested combination is Magento Open Source 2.4.9 with PHP 8.4.18. Use the PHP version supported by your Magento release. Check all requirements in `composer.json`, including the Inventory packages, JSON, internationalization and multibyte support. KramKit Core is optional.

Extract the package directly under `app/code/KramKit/ProductFeed` on staging. The registration file and Composer manifest belong at that level. Keep only one installed copy. Back up the database and review pending schema changes before deploying. A fresh installation adds ten module tables. Version 2.6 adds copy jobs and suggestions. Verify Magento Webapi, Email and SalesRule and refresh generated classes and REST configuration before enabling the new endpoints. Version 2.5 adds the seller listing journal. Check `justinrainbow/json-schema` against the manifest before using Walmart item setup. Version 2.4 adds two attribution tables and three nullable columns with one lookup index on `sales_order`. Version 1 upgrades keep profiles and runs, and add the revision, connection and remote item tables. Install PDO SQLite, DOM, XMLReader, zlib and cURL. Refresh generated classes, configuration, layout caches and Admin assets. Check the installed Guzzle, AWS SDK and phpseclib versions against the manifest. Google Application Default Credentials additionally require the Google authentication library. Before resuming an existing schedule, check the condition mapping and generate a new publication. A version 1 file provides an offer count for the first comparison. Exact changes and rollback become available with verified version 2 snapshots.

```sh
php bin/magento module:enable KramKit_ProductFeed
php bin/magento setup:upgrade
php bin/magento cache:clean config layout block_html
```

In production mode, include these steps in the site's deployment pipeline for all required locales.

```sh
php -d memory_limit=2G bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
```

Refresh the relevant Admin assets and configuration after upgrades. Check indexers and Magento cron before scheduling. Run generation and downloads with access to the same private storage. The directory uses mode 0700 and files use 0600. A shared filesystem must preserve the required ownership and permissions.

Under **System → Permissions → User Roles**, grant the appropriate resources and sign in again. View is the starting permission for an interactive role. These permissions cover all configured profiles. Restrict them to trusted operators.

| Permission | Intended access |
| --- | --- |
| View | Read profiles, settings and audit summaries |
| Manage | Change mappings and filters, preview products and set schedules |
| Run | Queue an audit or a generation on a saved revision |
| Download | Retrieve a protected feed or the full issue report |
| Publish | Approve or decline files, manage fetch URLs, view connection status and restore verified publications |
| Create and Publish Marketplace Listings | Review and submit seller commands with View, Manage and Publish access |
| Delete | Permanently remove a profile, its history and files |

A person who can manage a scheduled profile can change its future output. Assign this permission with the same care as publication access. The Magento Products permission controls links to the native editor.

## 2. Build the first profile

Open **Catalog → Inventory → Product Feeds and Catalog Audit** and choose **New profile**. Give it a name that identifies the destination and storefront. Select the active store view whose language, website assignment, default currency and guest prices match the intended landing pages.

Open **Explore 402 feed templates**. It starts with one primary layout for each of 215 [direct destinations](Destinations.md). Select **Shopping, advertising, affiliates and social commerce** to browse those 133 services together, or narrow the list to a single category. Use **Destination guide** to check onboarding. Choose **All types** and clear grouping for every template. Search by destination, field or product type. Compare known products and inspect **Blocking fields**. Use **Download comparison CSV** to hand the missing field counts to a catalog specialist. Choose **Use in draft** to apply a channel and format. Check custom columns before saving. Changing an existing profile's channel, format or store view revokes its active link. Use **Save as copy** to keep the existing delivery running.

| Destination | File choice | First checks |
| --- | --- | --- |
| Google Shopping | RSS XML | Check identifiers, variant options and target-country rules |
| Meta catalog | CSV or RSS XML | Check the brand or other supported identifier, product condition and item IDs |
| Data review or exchange | CSV | Import identifier columns as text to preserve leading zeros |

Use XML or quoted TSV for a Google Merchant Center file. Choose the appropriate destination preset and review the required fields. The selector distinguishes direct files from starter layouts that require further transformation. The Google CSV preset is a comma-separated exchange file. Review the [Google file guidance](https://support.google.com/merchants/answer/12631822?hl=en), [product specification](https://support.google.com/merchants/answer/7052112?hl=en) and [Meta catalog reference](https://developers.facebook.com/docs/marketing-api/catalog/reference) for the intended market and program.

Keep both intervals **Off** and the cron and clock time fields empty while working. Choose **Save as copy** to prepare a second channel. A copy starts without a schedule, history, existing files or a fetch credential. Saving an existing profile increments its revision, clears pending work and recalculates its next scheduled time. Refresh an outdated editor before making another change.

For a new offer choose a [listing profile](Listings.md). An approved publication provides the data for seller commands. Only a separately approved seller operation can create or activate a listing. Use [price and stock profiles](Marketplaces.md) for recurring updates. You can also export an approved snapshot to [Parquet](Parquet.md) or review [content drafts](Copy.md).

## 3. Map product data

Expand **Feed field mapping**. Drag sources into place or choose the target and add sources by keyboard. Preview a child SKU before choosing **Suggest mappings**. A suggested attribute is applied to the draft only when you select **Apply**. Refresh the preview and inspect several SKUs before saving. Enter attribute codes from the suggestions. Each expression selects the first nonempty source from left to right. Use `parent.` for the selected configurable parent. A fixed string starts with `=` and must come last. Empty optional mappings omit the value. No expression invokes PHP, templates or SQL.

| Field | Example | Meaning |
| --- | --- | --- |
| Title | `name` | Localized product name |
| Description | `description` | Plain text derived from the selected description |
| Brand | `parent.manufacturer` | Manufacturer of a configurable parent |
| GTIN | `ean` | Barcode stored on the sellable item |
| Color | `finish_color` | Localized option label for a custom variation attribute |
| Condition | `=new` | Use only if the selection consists of new products |
| Custom label 0 | `=Summer` | Merchant-defined grouping for campaigns |

To prefer the child brand, then use the parent, enter `manufacturer|parent.manufacturer`. To fall back from a standard color field to a custom one, use `color|finish_color`. Use the codes offered by your installation. Remove references to unavailable attributes before saving. The standard list includes names, descriptions and selected merchandising fields. Visible custom text, select and boolean attributes must be enabled for storefront display, listings or filtering, with specific allowances for recognized product identifiers.

**Never invent a GTIN or reuse a parent barcode across distinct variants.** The audit checks supported lengths, digits, checksum and selected channel restrictions. It cannot establish ownership of a barcode. An eligible item claims its normalized GTIN for this run. A later duplicate is rejected and references the first product ID. Missing identifiers have different consequences on each channel.

Use **Value replacements** to adapt exact option labels to the channel. Each line contains a destination field, the source label and its replacement. Use the same capitalization and spacing that appears in the source. For a multiselect, match the complete comma-separated label.

```text
gender:Men=male
gender:Women=female
condition:Pre-owned=used
color:Midnight=Blue
```

Replacements are available for availability, condition, gender, age group, color, size, pattern, material, brand and product type. Use the field codes shown in Admin. Gender, age group and condition are converted to lowercase after replacement. Profiles remain independent, so changes for one channel leave the others unchanged.

## 4. Select products and categories

Every scan starts with enabled products assigned to the selected website. Filters control which offers enter validation. For price limits enter decimal amounts without a currency sign. The minimum and maximum are inclusive and use the effective offer price in the default display currency. Missing prices and unresolved stock reach validation.

- **Stock filter** can retain both stock states or omit offers marked out of stock. A missing stock state blocks the offer. Stock uses the Magento website stock index. It reflects salability, including the store’s availability rules, and does not promise a quantity at checkout.
- **Product selection** includes all supported offers, variants only or standalone items only. Grouped and bundle products are reported as excluded.
- **SKU prefix** matches the beginning of the item or selected parent SKU. Matching is case sensitive.
- **Category IDs** accepts comma-separated IDs. A direct assignment on either the child or parent qualifies. Descendant categories are not automatically expanded.
- **Category mapping** assigns a Google category from the first matching line. It overrides the field mapping. Keep specific categories above broad ones.

```text
12=Apparel & Accessories > Clothing > Shirts & Tops
18=Apparel & Accessories > Clothing
```

The examples use illustrative Magento category IDs. Check the current taxonomy for your destination before sharing a file.

## 5. Verify variants, price and images

A visible configurable parent groups offers under its SKU. Each eligible simple or virtual child supplies its own SKU, price and stock. Its URL opens the parent with selected option IDs. [Google’s variant guidance](https://support.google.com/merchants/answer/6324507?hl=en) explains the relationship between a group and its individual offers.

If several enabled, visible parents qualify, the lowest product ID wins and the report flags the selection. The reader checks option validity, attribute sets, required options and eligible child links. A second offer pointing to the same variant selection is rejected. A missing child image can use the parent image with a warning. Confirm that the picture still shows the correct variant.

Check a generated link in a signed-out browser. Allow the theme to finish initializing the selection. Confirm that the expected options, image, stock and currency appear. Custom storefronts may interpret fragment parameters differently. The module installs no storefront scripts.

The reader uses the indexed regular and final prices for the guest customer group. A lower final price becomes a sale price. Display tax follows the selected store’s configuration and default tax context. Dual price display uses the excluding-tax amount. Prices are rounded to two decimal places. Verify destination-specific taxes, currency precision, required options, tier pricing and promotions independently. Cart-only discounts are outside this calculation.

The image check verifies local media files when local storage and the website host allow it. Separate media hosts, database media and remote storage use URL validation. Use the separate storefront inspector below for network checks and image resolution.

## 6. Preview and audit

### Product image sizes

Set **Maximum product image edge** to use the Magento product image cache or the store's configured image transformation URLs. Leave **Original image** selected to keep the initial URLs. Resizing applies to the main product image, parent fallback and extra gallery images. Choose 600, 800, 1,000, 1,200, 1,600 or 2,000 pixels. The local adapter preserves proportions and avoids enlargement. JPEG, PNG and WebP require a compatible image adapter. Check CDN behavior and channel minimum dimensions before using a new size. Preview one SKU and verify its actual image. Generating new cache entries consumes disk and CPU time on the first run. A full export refreshes the image URLs.

To include extra images, choose a count from 1 to 10 in **Extra gallery images per offer**. A mapped additional-image value takes precedence. Gallery selection excludes the main image, duplicate files and disabled entries. Choose a layout that includes `additional_image_link`. The Google and Meta legacy CSV layouts require explicit additional image columns.

Enter one child SKU in **Preview one SKU** or leave the field blank for the first 50 candidates in product ID order. Choose **Preview**. Up to 12 examples show the mapped fields and issues. Open **Sample file with up to three eligible offers** to see the serialized content. The preview reflects the sampled records. A full run checks the entire selection. The single-SKU lookup also explains scope exclusions. A missing SKU may be disabled or absent from the website. A sample cannot detect duplicates in the rest of the catalog.

Save the profile and choose **Queue audit**. The Magento cron worker checks every minute. Refresh the page to inspect **Run history**. The audit writes a private report. It leaves the published feed untouched.

| Finding | What to do |
| --- | --- |
| Missing required field | Look at the reported field, then check store-view overrides and fallback mappings |
| Invalid GTIN checksum | Compare the digits with the manufacturer’s barcode, including leading zeros |
| Missing Google identifiers | Supply genuine identifiers where applicable and check program rules |
| Missing Meta identifier | Supply a valid brand, GTIN or manufacturer part number |
| Unmapped variant axis | Map the actual option code, such as the store’s custom color attribute |
| Parent unavailable or no children | Review website assignment, enabled state, visibility and valid child options |
| Missing price or availability | Check currency rates, stock assignment and the relevant indexers |
| Invalid optional value | Review the mapping. Invalid optional values are omitted from the exported fields |

The issue report has one row per finding with product ID, SKU, outcome, severity, code, field and action. Clean products have no report rows. One SKU can contribute several findings. Errors block affected offers. Warnings leave offers eligible. Informational rows explain exclusions. Parent diagnostics are separate from the count of sellable offers.

## 7. Publish safely

Set **Minimum eligible percentage** to the smallest acceptable share of validated offers. Coverage is eligible divided by eligible plus rejected. Deliberate exclusions and parent records are outside that calculation. With 95 eligible offers and five rejected, a minimum of 96 blocks generation. Even at zero, an empty result is always blocked. A narrower filter can reduce the absolute number of offers without reducing coverage.

Verify the condition source. A mapping that ends in `=new` requires explicit confirmation when condition is part of the output. If products have multiple conditions, map their actual values. Set the identifier policy to require a GTIN or brand and MPN when needed.

| Safeguard | Default | Comparison |
| --- | ---: | --- |
| Minimum offers | 1 | Absolute number of eligible rows |
| Maximum removed | 20% | Previously published IDs absent now, including filtered products |
| Large price change | 30% | Absolute movement from the previous effective price |
| Maximum large changes | 15% | Share of matched IDs with large price changes |
| Maximum stock changes | 35% | Share of matched IDs with a different availability |
| Currency | Always checked | A currency change for an existing priced offer blocks publication |

For example, filtering 1,891 offers to a single valid SKU still yields 100% eligibility. The default removal limit blocks the replacement. Use **Download changes** to inspect SKU additions, removals, attribute changes, stock and price differences. To intentionally start a different assortment or currency, use a new profile. Recheck your thresholds against planned promotions.

Choose **Queue generation**. Compare the totals and issues with the preceding run. Download the feed and report from the completed row. The worker writes private, run-specific files under `var/kramkit_product_feed`. The current run ID changes only after the files have been completed and the database transaction succeeds.

### Review a candidate

Set **Approve each publication manually** to **Yes** if a publisher must review changes. A successful generation waits in Run history. Check the file, the change report and **Valid values by field**. A publisher can confirm and choose **Approve and publish** or **Decline candidate**. Only the most recent candidate can be approved, within 24 hours, while its profile revision, active publication and checksums still match. An expired candidate requires another generation. A declined candidate loses its feed files and keeps the reports. Older files continue to serve during review.

The equivalent CLI operations use a profile ID and a run ID. Choose the applicable operation.

```sh
php bin/magento kramkit:feed approve 7 --target=24
php bin/magento kramkit:feed decline 7 --target=25
```

The Publish permission is also required to turn off approval or restore a settings revision on an approval profile. Separate editing and approval roles when your workflow requires it. An operator who has both permissions can perform both actions.

### Provide a file

**Download GZIP** streams the same file as a compressed attachment. Append `&compression=gzip` to a private fetch URL when a recipient needs a gzip file. Use the original URL for uncompressed bytes. Verify which transfer format your destination expects.

**Create URL** is available after publication for a role with Publish access. Copy the HTTPS link when it is shown. Anyone holding the link can fetch the latest successful file for that profile. The module stores only a digest of its token. Configure your proxy and application logs to redact query strings and exclude this route from caching. Verify HTTPS, the correct website and every store-routing rule before configuring a third-party fetch.

**Rotate URL** invalidates the previous token. Update the channel with the replacement. **Revoke URL** stops subsequent fetches. A change of store, channel or file format clears both the active link and current snapshot. Other edits leave the last successful snapshot available until a successful refresh. Revoke it immediately if it contains data you must withdraw. Reports are never served by the external feed route.

**Restore this publication** verifies the feed and its comparison snapshot. It switches the active file, clears pending work and pauses generation until you save the profile again. Existing fetch credentials continue to refer to this profile. Check any remote account separately. An older publication is held for explicit synchronization if the remote worker already processed a newer one.

**Transfer profiles and restore settings** makes an earlier configuration a new revision. This can re-enable a schedule. The JSON copy includes supplemental data and excludes credentials, published files and history. Restrict access to a copy like any other catalog export. The import limit is 4 MiB. The Admin import creates a manual profile and clears condition confirmation. The CLI create operation uses the supplied settings, including schedules.

The worker retains the latest ten runs, the current publication, the latest nonfailed full run and the three most recent published runs. Save any required historical reports before they expire. Deleting the profile removes its files and history. Keep independent backups if long-term retention is required.

## 8. Automate and troubleshoot

Use `php bin/magento store:list` to find the target store ID. Edit a copy of the example JSON file outside the web root. The following example assumes a local file named `google.json` and profile ID 7. Substitute the ID returned by create.

```sh
php bin/magento kramkit:feed preview --file google.json --sku SHIRT-BLUE-S
php bin/magento kramkit:feed create --file google.json
php bin/magento kramkit:feed list
php bin/magento kramkit:feed show 7
php bin/magento kramkit:feed preview 7 --sku SHIRT-BLUE-S
php bin/magento kramkit:feed audit 7 --strict
php bin/magento kramkit:feed generate 7
php bin/magento kramkit:feed history 7
```

The CLI runs audits and generation immediately. Normal output is JSON. Validation errors can return a plain message. Exit code 1 signals an invalid command, a failed run or a blocked generation. With `--strict`, an otherwise completed check returns 2 for errors or insufficient coverage. Strict generation blocks publication if any audit error occurs. A strict profile applies the same rule to scheduled generations.

`rotate 7` prints a new secret URL. Run it only in a protected console. `revoke 7` disables it. Avoid copying credentials into tickets, logs or public dashboards.

For a five-field cron schedule, leave intervals off and clock times blank. Enter `*/15 8-18 * * MON-FRI` to run every quarter hour from 08:00 through 18:45 on weekdays in the selected time zone. The fields are minute, hour, day of month, month and weekday. Use numbers, three-letter English month and weekday names, lists, ascending ranges and positive steps. Sunday is 0 or 7. When both day fields are restricted without a leading asterisk, either day can match. The separate weekdays selector applies to clock times. Missing local times during a daylight saving transition are skipped. A repeated time has one scheduled slot. The next run is stored in UTC.

A schedule starts after 5, 15 or 30 minutes, or 1, 6, 12 or 24 hours. Choose one interval. For a local calendar schedule, turn both intervals off. Open **Specific times and publication safeguards** and enter up to 24 local times such as `06:15,18:30`. Choose weekdays with numbers from Monday (1) to Sunday (7), for example `1,2,3,4,5`. Supply an IANA zone such as `Europe/Paris`. A skipped hour has no run and a repeated time runs once. The dashboard displays the next due time in UTC. Leave times blank and intervals off for manual generation.

To enforce completeness, enter one minimum per selected field in **Minimum valid values per field (%)**, for example `brand=95` and `gtin=90` on separate lines. Coverage includes rejected offers. Deliberately filtered products and configurable parents are excluded. A rate below any threshold blocks generation. Review the failed fields and their counts before lowering a threshold.

Run times are targets. The default Magento cron group checks up to ten due profiles per pass. A profile lock protects concurrent generation and configuration changes. If a run appears stuck, inspect cron status, available storage, file ownership, index freshness and the Magento log before retrying. Never remove another worker’s lock.

The reader pages by increasing product ID. It commits private SQLite checkpoints every 1,000 products. A process interruption can resume on the same revision within two hours. The final output is rebuilt from the beginning, with disk-backed duplicate checks. A handled exception fails the run and removes its temporary files. Provide space for the catalog checkpoint, comparison indexes, retained output and reports. Use storage that supports SQLite locking. Large catalogs should be measured with their actual data and media setup. Products can change while a run is in progress. Regenerate after a large import finishes and its indexes are current.

## 9. Before connecting a channel

With publication permissions, open **Integration readiness** in the sidebar. This checks the web process locally. Verify the cron environment separately with `bin/magento kramkit:feed:doctor`. A configured connection still needs a test in the receiving account.

Verify the store-view text, availability, selected option, landing page, regular price, sale price and image for several representative SKUs. Check program-specific requirements for shipping, tax, apparel, age restrictions, custom goods and target countries. Import a small approved selection first and review the destination’s diagnostics. Local validation cannot guarantee marketplace acceptance.

## 10. Prioritize and repair issues

Enable **Repair supported validation errors before export** on a copy of the profile and generate a candidate for review. Check corrected fields and the number of offers that now pass. See [Safe export repairs](Repair.md) for the supported corrections and the Google replay limits.

Open **Priority fixes by sales** after a full audit. Manage and Magento Orders permissions are required. The top 25 affected SKUs are ordered by error severity, sales and optional clicks. Sales use invoiced merchandise less discounts and refunds for orders placed in the last 30 complete UTC days, in the current base currency, excluding canceled orders. Configurable sales use the child SKU. These are historical sales associated with a finding. They do not estimate lost revenue.

Use **Offer filters** to combine all or any conditions. Under transformations, build a rule to correct an entire selection in the feed. For example, replace an exact imported color label, or derive a custom label from an attribute and a condition. Preview several matching and nonmatching SKUs. Save a revision and run an audit to compare affected IDs before generation. Use the product edit link when the source catalog itself needs correction.

For a programmatic view, substitute the actual profile, revision, run and optional connection.

```sh
php bin/magento kramkit:feed priorities 7
php bin/magento kramkit:feed priorities 7 --connection=merchant-de
php bin/magento kramkit:feed versions 7
php bin/magento kramkit:feed export 7
php bin/magento kramkit:feed health 7
```

The connection option explicitly requests Google Merchant account clicks matched by offer ID. Shared IDs across markets may overlap. The result identifies account scope and a truncated report. To change settings use `restore 7 --target=3`. To switch the published file use `rollback 7 --target=42`. Both are commands under `php bin/magento kramkit:feed`.

## 11. Inspect a landing page

```sh
php bin/magento kramkit:feed:inspect 7 --sku=SHIRT-BLUE-S --fetch
php bin/magento kramkit:feed:inspect 7 --sku=SHIRT-BLUE-S --html=guest.html --image=shirt.jpg
```

Public network checks are opt-in. Use a configured public HTTPS host. Inspect up to ten published offers at a time. A static HTML response may not contain a selected variant, an event ID or a final guest price. Verify these in a signed-out browser after theme initialization. Use `--tracking-id` to supply an observed analytics ID. The inspector distinguishes an observed ID from the configured KramKit Google Analytics convention. It can check product structured data emitted by themes or SEO extensions, including KramKit SEO Suite.

## 12. Monitor delivery

Run the [publication pilot](Pilot.md) on the selected profile, then test one approved SKU. The [marketplace setup guide](Marketplaces.md) explains which listings can be updated and how to check the result. For campaign reporting, configure [consented click and order attribution](Attribution.md). A saved profile shows the last 30 UTC click days to administrators with both management and publication permissions.

Use `kramkit:feed health` from an independent scheduler to detect missed Magento cron runs. A failed check exits with code 1. Magento checks publications, failed connections and unconfirmed deliveries every 15 minutes and sends enabled alerts to the Admin inbox, limiting repeats of each event for a profile to once every six hours. When the active verified files are damaged and an older intact publication matches the scope, the monitor restores it and pauses the schedule. If cron itself stops, only an independent check can alert you.

Enable **Audit after catalog import** to queue audits on Magento product import batches and completed or partially applied KramKit Product Import runs. Pending work is coalesced. Confirm that indexing has caught up before generating. KramKit Store Health receives a scheduling probe, and KramKit AI Assistant can return local feed guidance. The Magento event `kramkit_product_feed_completed` and optional KramKit Webhooks topic `product_feed.completed` contain IDs, status and aggregate counts. Configure subscribers separately.

Configure outbound delivery on the server. Choose one connection per destination. Set up credentials and review a small test catalog before activating an automatic connection. A successful local publication can still be rejected remotely. Inspect **Remote delivery and channel status**, reconcile affected SKUs and explicitly retry after correcting the source. Items absent from a new feed stay in the remote catalog until separately removed. The connection reference contains configuration examples, retry behavior and deletion controls.
