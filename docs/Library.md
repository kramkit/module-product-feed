# Choose a feed template

Start with a store view, one known SKU and the destination’s import instructions. For a price-only refresh, decide whether the recipient expects a whole catalog or an update that matches existing IDs. A partial update requires an existing primary source.

## What the library counts

| Type | Templates | When to use it |
| --- | ---: | --- |
| Standard channel file | 224 | Start a primary catalog or a regional file. |
| Specialized assortment | 95 | Apply additional checks and a smaller set of output fields for a particular range of products. |
| Supplemental and inventory source | 24 | Update specific fields, stock or labels of existing Google offers. |
| Marketplace API creation | 5 | Prepare a [new listing](Listings.md), validate the seller requirements and verify publication. |
| Marketplace API update | 5 | Stage price and quantity for existing listings using a separately configured connection. |
| Partner handoff | 45 | Map or transform these columns using the account’s current workbook or API. |
| Custom export | 4 | Start with a general contract agreed with a recipient. |

The first three rows give 343 direct templates for 215 [direct destinations](Destinations.md). Including API profiles and handoffs brings the library to 246 named destinations. Each destination counts once across all formats, regions and use cases. For example, Google Shopping and all its assortment and supplemental files count as one destination. The four custom files have no assigned destination. See the [template index](Templates.md) for the complete list.

A direct template targets a documented file structure. Check onboarding, supported markets, eligible products, prices, media, acceptance and any partner-specific requirements in the receiving system. An accepted file and an approved advertisement are separate outcomes.

## Compare a sample

1. In Product Feeds and Catalog Audit, select a store view and prepare mappings. Open **Explore 402 feed templates**. The initial view groups primary files by destination. Choose a destination category or select **All types** and clear grouping to see every file. Search for a destination, assortment, identifier or canonical field. Filter by type and advertised file format. Use **Show one match per destination** to group results. That view omits custom files and prefers primary catalogs before supplemental files and handoffs.
2. Enter an enabled child SKU or leave it blank. Choose **Compare mapped offers**. The module uses up to 12 candidate rows from the first 50 products, including rows rejected by the current template. Parent products and filtered items do not count. A specific SKU still respects the draft filters.
3. Inspect warnings and **Blocking fields**. The compatibility filter includes only templates where all sample rows pass field checks. Keep the condition fallback warning separate. The comparison checks default layouts in their preferred format. A custom layout, another format, full-catalog duplicate checks and publication thresholds can produce different results.
4. Choose **Download comparison CSV** for the filtered results. The file includes counts, category, currency, guide link and field names and excludes product text and credentials. Editing mappings or the SKU clears the previous comparison.
5. Select **Use in draft** and inspect the selected channel, format and existing custom columns. Use **Save as copy** to preserve the old delivery. Run a preview and full audit before generating a candidate. Only enable scheduling after validating the published data at the destination.

The CLI uses the same sample and catalog. It accepts a saved profile ID or a local JSON definition. Set a real store ID in the file and substitute an enabled product SKU.

```sh
bin/magento kramkit:feed destinations
bin/magento kramkit:feed destinations kelkoo
bin/magento kramkit:feed templates
bin/magento kramkit:feed compare 17 --sku=SHIRT-BLUE-S
bin/magento kramkit:feed compare --file=/srv/feed-input/profile.json
```

## Assortment rules

There are 29 Google, 15 Meta, 16 Microsoft, 17 Pinterest and 18 TikTok assortment templates. Each inherits its destination’s column names and file formats. The extra checks describe purchasing and merchandising use cases. Choosing an assortment does not automatically filter the catalog.

- Use `google_footwear` to require a parent group, size, color, gender, age group and brand. Use `google_grouped` for variant families that must share option names and have distinct selections. A missing option needs a real attribute mapping.
- For book editions supply an ISBN-13 in GTIN. Refurbished and resale files require the matching condition. Multi-image templates reject repeated pictures and a second copy of the main image.
- For a timed sale, map the start and end timestamps and check that the sale price is below the regular price. A preorder or backorder needs an explicit status and availability date.
- For dimensional shipping include package length, width, height and weight. Use one unit for all three axes, with values from 1 to 400 cm or from 1 to 150 in. Product measurements describe the item outside the package. Use product dimensions of 1 through 3,000 cm or in, and positive product weights up to 2,000 g, kg, oz or lb per value. Supply the chosen unit with every measure.
- Use whole days for minimum and maximum handling time. Include shipping and return policy labels that already exist in the receiving account. Cost of goods must use the offer currency. A cost file contains confidential information. Restrict download access and keep these values out of shared campaigns.

See [Google product data](https://support.google.com/merchants/answer/7052112?hl=en), [product measurements](https://support.google.com/merchants/answer/11018531?hl=en), [shipping dimensions](https://support.google.com/merchants/answer/6324498?hl=en) and [cost of goods sold](https://support.google.com/merchants/answer/9017895?hl=en).

## Match existing Google offers

Choose a `google_patch_` template only when the primary feed uses the same SKU, language, label and target identifiers. Link the [supplemental data source](https://support.google.com/merchants/answer/14990942?hl=en) to its primary source in Merchant Center. Keep the standard quoted TSV layout and enable quoted fields when configuring import. Validate which source wins for each attribute.

The [inventory example](examples/google-inventory.json) writes the SKU, regular price and availability. Use a dedicated discount source when updating sale amounts and dates. For local inventory, map the location’s stock value and store code explicitly. Website availability alone cannot establish in-store stock. Test one matching ID and one unmatched ID, confirm the account report and check the resulting price or stock before expanding the schedule.
