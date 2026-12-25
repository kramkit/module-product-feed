# Draft Google product categories

Use category suggestions to prepare an optional `google_product_category` value for offers with an empty published category. Google automatically categorizes products and supports a merchant override using a numeric taxonomy ID. Review whether an override is useful before importing it. [Google Merchant Center category specification](https://support.google.com/merchants/answer/6324436)

## Run a local review

Download Google's plain-text taxonomy with IDs from the category specification. Choose the taxonomy language that matches the profile's published product content. The input accepts a UTF-8 file up to 4 MiB with up to 15,000 category rows using the `123 - Category > Subcategory` format. Comment and blank lines are allowed.

```sh
bin/magento kramkit:feed:classify 17 --taxonomy=/srv/feed-input/taxonomy-with-ids.en-US.txt \
  --file=/srv/feed-input/category-review.csv --limit=25
```

The command reads the current verified publication and checks the first 25 offers by default. Use `--limit` to inspect up to 250 offers per local pass. A published category is preserved. The matcher looks for category terms in the title and product type and uses the category hierarchy, brand and description for supporting context. It leaves a SKU out of the CSV when the offer lacks sufficient evidence or several categories fit about equally well. A header-only result means there were no suggestions in the offers inspected. The report includes the publication ID, taxonomy checksum, and review counts.

## Continue through a publication

If the report contains a nonempty `next_cursor`, run the command again with `--cursor=<next_cursor>` and a new output path. Each cursor refers to the next row in the same verified publication with the same taxonomy checksum. Stop when `next_cursor` is null. Restart from the beginning after updating either source. Keep one header when combining pages. Respect the supplemental file limits of 25,000 rows and 2 MiB.

The report counts populated categories absent from the chosen taxonomy under `unrecognized_category` and lists up to 12 affected SKUs. Text paths use the taxonomy language, spelling and case. Check localized paths and renamed categories before making changes. These offers keep their original values and are excluded from suggestions.

## Use OpenAI for ambiguous matches

Configure the OpenAI provider, dedicated key and a Structured Outputs model using [the title ranking environment variables](Enrichment.md#optional-title-ranking-with-openai). Run the doctor command to check configuration and, if needed, probe the model with synthetic data. [Integration diagnostics](Diagnostics.md)

```sh
bin/magento kramkit:feed:classify 17 --taxonomy=/srv/feed-input/taxonomy-with-ids.en-US.txt \
  --file=/srv/feed-input/category-review-ai.csv --limit=10 --ai
```

This opt-in inspects up to ten offers and can make one OpenAI request. Charges may apply. The request sends published titles and product types for ambiguous offers with a small shortlist, plus their candidate IDs and taxonomy paths. Review the source text and applicable provider data policies before using it. The response may only select one of the allowed IDs for each offer or abstain. Invalid choices, refusals and incomplete responses fail the command. The request uses `store=false`. Without `--ai`, all classification runs locally. [OpenAI Structured Outputs](https://developers.openai.com/api/docs/guides/structured-outputs)

## Apply reviewed suggestions

Open the newly created CSV outside the Magento extension directory. It contains two columns, `sku` and `google_product_category`. Keep SKU cells as text to preserve their exact values, including leading zeros. Verify each category against the taxonomy and remove rows you do not want to apply.

If the profile already has supplemental data, merge the approved categories into the existing supplement before importing because an import replaces that supplement. Validate the final file, import using the current revision, then audit the feed.

```sh
bin/magento kramkit:feed:enrich check 17 --file=/srv/feed-input/category-review.csv
bin/magento kramkit:feed:enrich import 17 --file=/srv/feed-input/category-review.csv --revision=6
bin/magento kramkit:feed audit 17
```

The classify command creates the review file only. The supplemental import and later publication are separate actions. [Supplemental feed data and content suggestions](Enrichment.md)
