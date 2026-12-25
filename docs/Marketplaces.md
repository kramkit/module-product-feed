# Price and stock on existing marketplace listings

For [new listings](Listings.md), use the separate creation profile and verify its seller receipt. You can link that profile to this one by connection name with `listing_source`. Leave the marketplace ID mapping empty when using this link. The update profile will select only verified SKUs in its own store and use their stored seller references.

Start with an isolated seller account and one existing offer. These connections update absolute price and inventory. They do not create a listing, assign product categories, manage fulfillment, import marketplace orders or delete an offer that disappears from the local snapshot. Keep the listing content handoff profiles for categories that need a separate workbook or listing workflow.

## Prepare a profile

1. Use a separate profile and deployment connection per destination. Choose the correct store, currency and tax display. Select a **Price and stock API** template with default JSON Lines, all stock states, native availability and no custom layout. The module enforces strict publication. Enable manual approval during testing.
2. Map `quantity` to a trusted product attribute holding the integer allocation for this seller location. With **Limit marketplace quantity to Magento salable stock** enabled, the mapped quantity acts as a cap. The module uses the website stock, reservations and inventory threshold, floors available units and never exceeds that cap. The check blocks unmanaged stock or negative thresholds for positive allocations. It repeats immediately before submission and marks an insufficient allocation as `allocation_changed`. Regenerate and review the offer. This option does not reserve stock or divide it between marketplaces. Without the limit, supply an independently managed allocation and never use a fixed positive quantity across a production catalog. For unavailable products the allocation must be zero. Check inactive or removed listings separately.
3. Confirm that the canonical ID matches the seller SKU, the current promotional price is intended and the offer reference belongs to that SKU. A discounted price replaces the remote selling price. Schedule a new full generation when a promotion ends. Do not let two feeds or independent inventory writers manage the same allocation.
4. Audit, generate, review the change report and approve the snapshot. Run the [publication pilot](Pilot.md). Marketplace writes require a current revision, intact files and a full scan within 24 hours.
5. Configure the connection in `app/etc/env.php` with credentials in the environment. Keep `allow_writes` and `automatic` false. Compare `plan` with the seller console and run `verify` to check the live listing without modifying it.
6. For an authorized trial, set `allow_writes` to true and run `sync` with the exact SKU. Check the independent readback. Use `reconcile` for pending responses. Only enable automatic processing after confirming the test and reviewing the rest of the profile. Schedule regular full runs to replace stale snapshots.

Read the [Amazon US and Walmart Marketplace US guide](USMarketplaces.md) and [Allegro and Kaufland guide](EUMarketplaces.md) for authorization, currency, location and update rules.

## eBay Inventory API

Use an existing published fixed-price Inventory API offer. Map `marketplace_id` to its numeric offer ID. The seller SKU and marketplace must match the offer. The connector checks the SKU's shipping quantity and only updates the selected offer allocation within that capacity. It leaves shared inventory unchanged. Inventory managed through other listing mechanisms requires separate onboarding.

Add a named connection inside `kramkit_feed_remote`. Use a seller token authorized for the `sell.inventory` scope. The account label identifies the deployment connection. Verify the seller identity in the account before enabling writes.

```php
'ebay-de-test' => [
    'enabled' => true, 'allow_writes' => false, 'automatic' => false,
    'type' => 'ebay', 'profile_id' => 14, 'account' => 'test-seller',
    'environment' => 'sandbox', 'marketplace' => 'EBAY_DE',
    'token_env' => 'PRODUCT_FEED_EBAY_TOKEN',
],
```

For token renewal replace `token_env` with `client_id_env`, `client_secret_env` and `refresh_token_env`. Each value names a separate environment variable. The production endpoint requires an explicit `production` environment and its own credentials. Supported marketplace suffixes for `EBAY_` are US, GB, CA, AU, DE, FR, IT, ES, NL, AT, IE and PL. Prices must match the marketplace currency.

```sh
bin/magento kramkit:feed:pilot 14
bin/magento kramkit:feed:remote plan 14 ebay-de-test --sku='TEST-001'
bin/magento kramkit:feed:remote verify 14 ebay-de-test --sku='TEST-001'
```

After authorizing one sandbox update, use the following commands.

```sh
bin/magento kramkit:feed:remote sync 14 ebay-de-test --sku='TEST-001'
bin/magento kramkit:feed:remote reconcile 14 ebay-de-test --sku='TEST-001'
bin/magento kramkit:feed:remote verify 14 ebay-de-test --sku='TEST-001'
```

See the [eBay offer update contract](https://developer.ebay.com/develop/api/sell/inventory_api/offer/bulkUpdatePriceQuantity) and the [Inventory API reference](https://developer.ebay.com/api-docs/sell/inventory/overview.html).

## Pending or failed operations

The worker records intent before sending a command. A network ambiguity requires readback. A successful response alone cannot mark a marketplace update as applied. An asynchronous handle stays attached until the provider finishes processing it. A new snapshot waits for prior in-flight operations. A write slice processes up to 20 offers within the available worker time. Check the per-SKU state in `status` before retrying.

Use `reconcile` to check a staged item, including an operation that exhausted automatic polling. Confirm the provider has finished before retrying an unconfirmed write. Review `rollback_hold` before requesting an explicit baseline. The baseline can replay an entire publication. Rolling back a file does not undo an external sale or restore a seller's previous values.
