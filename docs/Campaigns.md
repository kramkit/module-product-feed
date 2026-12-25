# Campaign attribution and title experiments

Set campaign options on a feed profile, preview the resulting title and landing URL, then publish the profile. The options apply to exported offers in that profile’s store view.

## Campaign links and labels

- Set any of **UTM source**, **UTM medium**, **UTM campaign**, **UTM campaign ID**, **UTM term**, and **UTM content**. Enter values as plain text. The feed encodes each value when building the URL.
- The feed preserves existing query parameters, including storefront variant selections. By default, existing UTM keys and URL fragments take precedence. Set a **Landing page fragment** as plain text without the leading `#`. Enable **Replace configured values** to replace existing keys and fragments for the values you supply.
- To send a campaign tag in a channel’s custom label field, select a slot and enter a tag of up to 64 letters, digits, dots, underscores, or hyphens. Start with a letter or digit. For an active title experiment, the label value includes `-control` or `-variant`. The existing label takes precedence unless replacement is enabled.
- If the channel rejects the resulting URL format or length, the feed keeps the original URL. Use catalog and campaign identifiers in these fields and review the published output.

## Configure a title experiment

1. Provide a short **Title experiment key**, such as `spring-title-2027`, and a **Variant title format**. The control cohort uses its normal feed title.
2. Build the variant from `{title}` and one or more of `{brand}`, `{color}`, `{size}`, `{material}`, and `{pattern}`. Use spaces or punctuation to separate fields. For example, `{brand} {title} ({color})` uses the mapped brand, title and color. Missing, invalid or over-limit values can leave the original title in the variant cohort.
3. Set the variant percentage from 1 to 99. The default is 50%. Item-group assignment keeps sibling variants together and falls back to SKU for standalone offers. Choose SKU assignment to allocate each offer individually.
4. Optionally use `{cohort}` in **UTM content**, such as `titles-{cohort}`. Preview representative SKUs before publishing and check the title, link and any channel label after publication.

Keep the experiment key, assignment unit, allocation, and title format stable throughout measurement. Changes in product groups, product data or eligible offers can change the live comparison. Set a new key for a separate experiment. The publisher retains the same offer IDs and applies the profile’s normal publication safeguards.

For custom layouts, include the canonical title and ID fields. Group assignment also needs the item group field. Include the link and selected label fields when using the corresponding campaign options.

## Compare cohorts

In Admin, open **Run and publication → Campaign performance and title experiments**. Paste an aggregate CSV of up to 2 MiB and choose **Compare performance**. Leave the box empty to count the assigned offers. The preview uses the current publication and discards the submitted metrics after calculation. A newer publication requires a reload. Never include customer or order identifiers.

A percentage-point comparison is available when both groups have measured CTR. A positive value means that the observed variant rate is higher. Different products and traffic mixes can affect this comparison. It does not establish a causal improvement or select a winner.

For larger files or Google account metrics, run the report on the Magento host. Use the campaign’s verified publication and its **published run ID** when recording results.

```shell
bin/magento kramkit:feed:campaign 42
bin/magento kramkit:feed:campaign 42 --metrics=/path/to/campaign-metrics.csv
bin/magento kramkit:feed:campaign 42 --connection=google-main --from=2027-03-01 --to=2027-03-31
```

The report shows offer counts, assignment unit counts, metric coverage, and unmatched metric SKUs as a count. With an active title experiment it compares the assigned control and variant cohorts, including variant offers that kept the original title. Grouped tests can have unequal offer counts because groups differ in size. The first command measures catalog assignment only.

Use a local UTF-8 CSV to compare aggregate data for the same measurement period and campaign scope. Set one row per exact offer SKU and use only the following column names. Include `sku` and the metric columns available to you.

```csv
sku,impressions,clicks,revenue,spend,currency
SHIRT-BLUE-S,1200,36,260.00,48.00,EUR
SHIRT-BLUE-M,850,17,,,
SHIRT-RED-S,410,8,0.00,12.00,EUR
```

Leave unmeasured cells empty. A literal zero represents a measured zero. Use decimal points and a three-letter uppercase currency code for monetary values. Keep order details, customer identifiers, and contact information outside the file. The local file limit is 32 MB and 100,000 SKUs.

CTR is total clicks divided by impressions for offers that have both measurements. Monetary totals are grouped by currency. ROAS, when available, divides the revenue by spend for offers measured on both amounts in that currency. A zero denominator leaves the rate unavailable.

A Google Merchant connection with reporting access supplies impressions and clicks at account scope, across the response’s marketing methods, keyed by offer SKU. The JSON output identifies the date range and flags a truncated response. Use a scoped CSV for revenue, spend, or a campaign-level comparison, especially when multiple account feeds share offer IDs.

Report totals reflect the supplied measurements for the current publication. Review sample counts and pick a window where the reported offer IDs and settings match the running experiment before drawing conclusions.
