# Draft product copy for review

Use the copy command to suggest alternate titles and shorter descriptions for specific offers in a verified publication. The selected profile must publish both title and description columns. The command uses the same publication checks as [the published feed pilot](Pilot.md).

Make `KRAMKIT_FEED_OPENAI_KEY` and `KRAMKIT_FEED_OPENAI_MODEL` available in the Magento CLI environment. Use a dedicated API key and a Responses API model that supports Structured Outputs. The command uses these existing environment variables independently of the configured title ranking provider.

Run the command with one exact SKU and a new local file path. Add `--send-to-openai` for each invocation to authorize the API request. API fees may apply.

```bash
bin/magento kramkit:feed:copy 12 --sku='TOTE-1042' \
    --file='/private/review/tote-1042.csv' --send-to-openai
```

Repeat `--sku` for a batch of up to ten distinct published offers. Every selected SKU must be present before the request is sent.

```bash
bin/magento kramkit:feed:copy 12 --sku='TOTE-1042' --sku='TOTE-1043' \
    --file='/private/review/tote-batch.csv' --send-to-openai
```

The request sends approved, plain-text title facts and complete description sentences for those offers. The API receives numbered selections without the SKU column, price, stock, image URLs, or account details. The command filters source text with markup, links, email addresses, spreadsheet formulas, and known product identifiers. It sets `store: false` on the request. OpenAI project data controls apply. [OpenAI API data controls](https://developers.openai.com/api/docs/guides/your-data)

The structured response chooses which existing title facts to display and which existing description sentences to retain. Magento assembles the suggestions locally from those selections. Description sentences retain their publication order. Measurements and identifiers come from the existing selected facts. Review each suggestion in context so abbreviating the copy preserves relevant qualifiers and customer information. [OpenAI Structured Outputs](https://developers.openai.com/api/docs/guides/structured-outputs)

The output is a private supplemental CSV with `sku`, `title`, and `description` columns. Blank content cells indicate that no change was suggested for that field. `no_suggestions` means the selected facts yielded no change and no file was created. A refused, incomplete, or invalid response leaves the file unwritten. If the approved publication changes during drafting, obtain a fresh draft for the current publication.

Review and edit the CSV before validating it with `kramkit:feed:enrich check`. Use the documented supplemental import procedure if you choose to apply reviewed replacements. The copy command only creates a review file. [Supplemental content and title suggestions](Enrichment.md)
