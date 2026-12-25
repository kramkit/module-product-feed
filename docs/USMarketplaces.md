# Amazon US and Walmart Marketplace US price and stock

Use [creation profiles](USListings.md) for new listings. Use the `amazon_sync` or `walmart_sync` profile for existing seller SKUs. Set the profile to a US store view with USD prices. The accepted feed must expose the exact marketplace SKU as `id`, the current base `price`, `availability`, and a nonnegative whole-number `quantity`. An active `sale_price` becomes the price submitted to the marketplace. Use a price field in `12.34 USD` format. If you include `warehouse_id`, it must match the connection’s fulfillment location.

Each connector writes an absolute price and quantity. A submission receipt records acceptance, and a separate read checks both values against the accepted feed. Inventory updates can take time to appear. When the marketplace returns different values, the operation remains unconfirmed until readback matches. The connectors operate on items and fulfillment locations that already exist on the seller account.

## Amazon US

Register a Selling Partner API application with the Product Listing role and authorize it for the seller account. Put the environment variable names in the connection and provision their values for the Magento CLI and cron processes. The example uses Login with Amazon refresh credentials. For an externally rotated access token, replace all three refresh settings with `'token_env' => 'PRODUCT_FEED_AMAZON_US_TOKEN'`.

Add this entry inside the top-level `kramkit_feed_remote` array in `app/etc/env.php`.

```php
'amazon-us' => [
    'enabled' => true,
    'allow_writes' => false,
    'automatic' => false,
    'profile_id' => 12,
    'type' => 'amazon',
    'account' => 'A1EXAMPLE12345',
    'client_id_env' => 'PRODUCT_FEED_AMAZON_CLIENT_ID',
    'client_secret_env' => 'PRODUCT_FEED_AMAZON_CLIENT_SECRET',
    'refresh_token_env' => 'PRODUCT_FEED_AMAZON_US_REFRESH_TOKEN',
],
```

`account` is the Amazon Seller ID. The connector selects the US store (`ATVPDKIKX0DER`), retail audience `ALL`, and merchant-fulfilled channel `DEFAULT`. Leave `warehouse_id` blank or set it to `DEFAULT`. The connector merges `our_price` and the `DEFAULT` fulfillment quantity into the existing listing. Amazon controls FBA inventory and its marketplace-native promotions. If an active Amazon discount masks the newly submitted price, the live retail price can differ and verification stays unconfirmed. Readback uses the current retail offer and live merchant-fulfilled quantity, which can change when a unit sells.

- [Connect to Selling Partner API](https://developer-docs.amazon/sp-api/docs/connecting-to-the-selling-partner-api)
- [Manage purchasable offer](https://developer-docs.amazon/sp-api/docs/manage-purchasable-offer)
- [Merge a listing](https://developer-docs.amazon/sp-api/docs/merge-a-listing)
- [Read a listings item](https://developer-docs.amazon/sp-api/reference/getlistingsitem)

## Walmart Marketplace US

Provision seller-specific API credentials with item read, price write, and inventory read and write access. Add this entry inside the same `kramkit_feed_remote` array.

```php
'walmart-us' => [
    'enabled' => true,
    'allow_writes' => false,
    'automatic' => false,
    'profile_id' => 13,
    'type' => 'walmart',
    'account' => '43423324',
    'ship_node' => '1000005050',
    'client_id_env' => 'PRODUCT_FEED_WALMART_US_CLIENT_ID',
    'client_secret_env' => 'PRODUCT_FEED_WALMART_US_CLIENT_SECRET',
],
```

`account` identifies the Walmart seller. Use credentials belonging to that seller. The seller credentials example exchanges the client ID and secret for a short-lived access token. For a delegated solution provider integration, use the authorized seller’s Partner ID as `account` and add `'refresh_token_env' => 'PRODUCT_FEED_WALMART_US_REFRESH_TOKEN'` to exchange its refresh token. For an externally issued access token, set only `'token_env' => 'PRODUCT_FEED_WALMART_US_TOKEN'` for authorization. If Walmart issued a Consumer Channel Type, add it as `channel_type`.

Set `ship_node` to the Walmart ship-node ID for seller-fulfilled inventory, with one location per account connection. Set `warehouse_id` to that same ship-node ID or omit it. Walmart uses one base price per SKU. The connector sends the price and inventory as two requests, so a rejected stock update may leave an accepted price update in place. After correcting the reported error, retry the approved SKU. The inventory comparison uses `inputQty` for the exact ship-node ID and checks the `EACH` unit. Reservations can change Walmart’s available-to-sell quantity independently.

- [Token API](https://developer.walmart.com/us-marketplace/reference/tokenapi)
- [Update a single item’s price](https://developer.walmart.com/us-marketplace/reference/updateprice)
- [Read an item by SKU](https://developer.walmart.com/us-marketplace/docs/get-an-item)
- [Update stock by ship node](https://developer.walmart.com/us-marketplace/reference/updatemultinodeinventory)
- [Read stock by ship node](https://developer.walmart.com/us-marketplace/docs/single-item-inventory-by-ship-node)

## Verify an approved SKU

Publish both profiles before running these examples. Replace the sample IDs and SKU with values from your deployment. Keep `automatic` disabled during a single-SKU trial. `plan` shows the account binding and absolute writes without contacting the marketplace. `verify` reads the selected offer without changing it.

```bash
bin/magento kramkit:feed:remote plan 12 amazon-us --sku='TEST-001'
bin/magento kramkit:feed:remote verify 12 amazon-us --sku='TEST-001'
bin/magento kramkit:feed:remote plan 13 walmart-us --sku='TEST-001'
bin/magento kramkit:feed:remote verify 13 walmart-us --sku='TEST-001'
```

When the account, SKU, price, and stock are approved for live updates, set `allow_writes` to `true` for that connection. Use `sync` for the selected SKU, then `reconcile` to refresh its recorded observation. Look for a matching price and quantity and the `applied` state.

```bash
bin/magento kramkit:feed:remote sync 12 amazon-us --sku='TEST-001'
bin/magento kramkit:feed:remote reconcile 12 amazon-us --sku='TEST-001'
bin/magento kramkit:feed:remote sync 13 walmart-us --sku='TEST-001'
bin/magento kramkit:feed:remote reconcile 13 walmart-us --sku='TEST-001'
```
