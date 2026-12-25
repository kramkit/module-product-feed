# Safe export repairs

Enable **Repair supported validation errors before export** for one profile and preview a representative sample. Keep publication approval enabled for the first full run. Corrections happen after mapping, supplements and rules. They affect generated offers only. The Magento product, source attributes and profile mappings remain intact.

| Finding | Correction |
| --- | --- |
| GTIN with grouping spaces, tabs or hyphens | Remove separators only if the digits pass length, checksum and destination checks. |
| Blank required title or description | Try the same product's name or short description. |
| Blank required color, size, material or pattern | Try the matching option of this exact variant. |
| Overlong title or description | Collapse whitespace and trim to the destination limit using UTF-8 characters. Review significant text at the end. |
| Disallowed separators in a catalog text cell | Replace commas and line breaks with spaces and check the new value. |
| Unrecognized condition, gender or age group | Trim whitespace and normalize letter case only when the result passes validation. |

The module validates the corrected row again. Duplicate identifiers, unsafe stock data, unresolved blocking findings and publication thresholds still apply. The report includes `repaired_<field>` information rows. `repaired_offers` counts rows with corrections and `rescued_offers` counts initially blocked rows that now qualify. The module does not invent identifiers or replace prices, stock values, links or legal product facts. Use [supplemental data](Enrichment.md) to supply reviewed SKU-specific content and regenerate the profile.

## Rejected Google offers

Use [single-SKU verification](Connections.md) to compare the live price and availability with the approved snapshot. Inspect the actual `productStatus` in the [Merchant API product diagnostics](https://developers.google.com/merchant/api/guides/products/list-products-data-issues). Resolve landing page, policy, missing attribute and tax issues at the source. A corrected approved payload is picked up by the next normal sync.

For a known mismatch between Google’s stored values and the current approved offer, enable profile repairs and set both of these connection options. Replace the placeholder with the exact reviewed code from the account. Map each code to its affected attribute, one of `price`, `salePrice` or `availability`.

```php
'repair_rejections' => true,
'repair_issue_codes' => [
    'REPLACE_WITH_OBSERVED_PRICE_ISSUE_CODE' => 'price',
],
```

During regular unscoped synchronization the worker checks processed offers. A replay requires a disapproval, no pending review, the same Google data source and exact agreement between the observed differences and approved issue fields. Unknown or additional problems, truncated results, missing credentials, stale or changed publications and damaged files prevent this replay. Planning, verification and manual reconciliation cannot initiate the replay.

The worker reserves one attempt per current payload before sending. A failed or ambiguous response requires review. A `repair_submitted` observation means the provider accepted the submission for processing. Check `verify` again after review. An unchanged rejection cannot trigger a loop. To disable automatic replay remove the two connection options. Other destinations retain their normal review and retry workflow.
