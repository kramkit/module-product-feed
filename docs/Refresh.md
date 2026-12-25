# Fast price and stock refresh

Enable the two-minute refresh on a compatible profile with a regular full-generation schedule. Generate and publish the full feed after enabling refresh or changing the profile. Magento cron can then refresh its indexed guest prices and website stock in between full runs.

To run a refresh from the Magento root:

```sh
bin/magento kramkit:feed:refresh 123
```

Replace `123` with the saved profile ID. The command exits successfully after publication or when the verified data is unchanged. Unchanged runs retain the existing file and skip completion notifications. Review a skipped, blocked, or failed result before retrying.

Choose a full-generation interval that keeps the initial publication within 24 hours. Refresh stops when the full publication is too old or the revision changes. A refresh never extends the full publication’s lifetime. Manual approval and automatic refresh cannot be combined on one profile. A due or queued full run takes priority.

Magento cron checks eligible profiles every two minutes. Each pass reads the previous offer set in batches and compares indexed values. The process still verifies and writes a complete candidate file. Time to publication depends on catalog size, index health, storage and cron capacity. Remote processing runs separately.

Refresh supports primary retail feeds for Google Shopping, Meta, Microsoft Merchant Center, TikTok and Pinterest. The layout must include the offer ID, availability, regular price, sale price and item group ID. Use Magento stock for availability and include both in-stock and out-of-stock offers. Profiles with price or category filters, custom rules, or mapped offer dates and promotion codes require full generation.

The refresh starts from the current verified publication and reads its product IDs in batches. It uses Magento's indexed guest prices, the selected store's currency and tax settings, and the Magento stock index for the website. Finish any pending price or stock indexing before refreshing. A disabled product, removed website assignment, invalid parent relationship, or replacement under the same SKU cannot carry forward the original offer. Removals, large price changes, stock changes and currency changes remain subject to the profile's publication safeguards.

The full schedule adds newly eligible products and refreshes other catalog content, including images, URLs, descriptions, category data and variant selections. Run a full generation after changes to storefront URLs or product relationships if the published feed needs those changes immediately. A rollback pauses scheduled generation and refresh until the profile schedule is restored.
