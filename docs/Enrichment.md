# Supplemental feed data and content suggestions

Use a supplement when a channel needs catalog content specific to one profile or store view. Each saved profile revision contains its own copy of the supplement. Preview, audit and generation use that copy.

## Enter or import a supplement

In the profile editor, open **Supplemental feed data**, select the format and join mode, and paste a UTF-8 CSV or TSV. Start with a `sku` column and at least one supported content column.

```csv
sku,title,color,custom_label_0
TSHIRT-BLUE,"Classic cotton T-shirt, blue",Blue,Summer
TSHIRT-RED,,Red,Summer
```

- Each SKU is case-sensitive. Keep leading zeros by using text cells in spreadsheets. Include each SKU once.
- **Keep existing values** fills empty mapped fields. **Replace with supplied values** applies every nonblank supplemental value. In both modes, blank cells leave the current value as it is.
- Supported content includes `title`, `description`, `brand`, `gtin`, `mpn`, `color`, `size`, `material`, `pattern`, `gender`, `age_group`, `google_product_category`, `product_type` and `custom_label_0` through `custom_label_4`. The column allowlist keeps offer IDs, item group IDs, prices, stock and URLs under the normal feed configuration.
- A value must pass the channel's field validation. Quote fields containing separators, double quotes or newlines. Escape an embedded double quote by doubling it. The importer rejects formula-like cells, invalid UTF-8 and malformed rows.
- The limit is 2 MiB and 25,000 SKU records per profile. Use the CLI for larger files within that limit or for scripted profile management.

To validate a local CSV and then save it in profile 17 when the current revision is 6:

```bash
bin/magento kramkit:feed:enrich check 17 --file=/srv/feed-input/content.csv --mode=override
bin/magento kramkit:feed:enrich import 17 --file=/srv/feed-input/content.csv --mode=override --revision=6
bin/magento kramkit:feed audit 17
```

Use `--format=tsv` for tab-separated files. The default format is CSV and the default mode is fill. Import replaces the previous supplement in a new profile revision. Combine retained rows and approved changes into one file when updating an existing supplement. To remove a supplement, clear its data in the profile editor and save.

Review the supplemental counts on your preview or audit. **Matched** counts distinct supplemental SKUs found among offers reaching the content join. **Changed** counts matched SKUs with a changed field, **cells changed** counts changed values, and **unused** counts supplemental SKUs that never reached the join. Catalog scope, stock, price and product eligibility filters can exclude an otherwise valid SKU. Rules and channel validation still run during the normal feed workflow. Use a full audit to measure coverage across the entire profile.

## Draft content suggestions for review

Once a profile has a verified publication, use `suggest` to create a local CSV with a new filename.

```bash
bin/magento kramkit:feed:enrich suggest 17 --file=/srv/feed-input/review.csv --limit=25
```

The command reviews the published offers. It can add verified brand or variant values to titles and propose missing variant fields from the exact child product in the same store view. Only values actually available in the publication or that child's catalog attributes are used. Review each candidate for current catalog accuracy, channel relevance and wording. Remove any unwanted rows or cells before importing. Use `--sku=TSHIRT-BLUE` for a single published offer. A file may contain only its header when the selected offers have no suitable improvements.

Use `--mode=override` when importing reviewed title changes. A generated CSV can be combined with an existing supplement, validated with `check`, and imported against the current profile revision. Audit the saved revision before generating a publication.

## Optional title ranking with OpenAI

The CLI can use the [Responses API with Structured Outputs](https://developers.openai.com/api/docs/guides/structured-outputs) directly. Set `KRAMKIT_FEED_AI_PROVIDER=openai`, `KRAMKIT_FEED_OPENAI_MODEL` to a model that supports this contract and `KRAMKIT_FEED_OPENAI_KEY` to a dedicated server-side key. Keep these values in server configuration outside profile exports. The module uses the fixed OpenAI Responses endpoint and requests `store=false`. Review your provider's data policies and charges before opting in.

```sh
bin/magento kramkit:feed:enrich suggest 17 --ai --limit=5 --file=/srv/feed-input/ranked.csv
```

This operation sends up to ten sets of title facts to the selected service. Check that the source fields contain only public catalog text. Only known keys in the response can be used to assemble each draft. Incomplete responses, refusals and invented facts produce no import. No paid service is invoked without `--ai`. The command never applies a suggestion automatically.

## Optional merchant AI service

Set `KRAMKIT_FEED_AI_PROVIDER=merchant` or leave the provider unset. Set the `KRAMKIT_FEED_AI_URL` server environment variable to a merchant-controlled HTTPS service that implements the contract below. If it requires a bearer token, provide `KRAMKIT_FEED_AI_TOKEN` through the server's secret management mechanism. Limit access to the environment and to generated review files.

Run `suggest` with `--ai` to request one title-ranking response for up to ten offers. This option sends the published title and available brand, color, size and material facts for each eligible candidate. The script reassembles approved pieces into a draft title locally and validates field length. Current prices, SKUs, URLs, descriptions, store details and customer information are outside the request contract. Review the catalog content being sent and your service's data handling before enabling the option. Normal imports, previews, audits, generation and CLI suggestions without `--ai` run locally.

The service accepts a JSON POST. Fact fields beyond `title` vary per item.

```json
{"items":[{"title":"Classic cotton T-shirt","brand":"Étoile","color":"Bleu"}]}
```

It returns one array of fact keys per input item, in the same order. A candidate uses the original title and can include available facts to emphasize. Return an empty array for an item to skip its title suggestion.

```json
{"orders":[["brand","title","color"]]}
```

A successful response uses HTTP 200 and fits within 16 KiB. The CLI uses a short connection and response timeout and follows no redirects. Review the output CSV and import it explicitly to apply any changes.
