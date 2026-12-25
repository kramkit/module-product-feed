# Create fixed-price listings on eBay

Use an `ebay_listing` Product Feed profile to create an inventory item, create its fixed-price offer, and publish the offer as an eBay listing. Each selected SKU becomes a single Good ’Til Cancelled listing. The Inventory API assigns an offer ID and a listing ID. Use the [verified listing handoff](Listings.md) for automatic offer ID selection or map the offer ID in the eBay price and inventory profile.

## Seller setup

1. Enable eBay business policies. Prepare a payment policy, a return policy, and a flat-rate or free shipping policy in the target marketplace. Record their three policy IDs. Prepare an enabled eBay inventory location and record its merchant location key. [eBay listing requirements](https://developer.ebay.com/api-docs/sell/static/inventory/publishing-offers.html)
2. Authorize the seller credential for `https://api.ebay.com/oauth/api_scope/sell.inventory` and `https://api.ebay.com/oauth/api_scope/sell.account.readonly`. Use the existing `client_id_env`, `client_secret_env`, and `refresh_token_env` settings for automatic renewal, or supply the name of an environment variable containing a seller access token in `token_env`. [eBay OAuth scopes](https://developer.ebay.com/api-docs/static/oauth-scopes.html)
3. Supply `client_id_env` and `client_secret_env` so the connector can request a Taxonomy application token for `https://api.ebay.com/oauth/api_scope`. If you supply a short-lived application token yourself, use `taxonomy_token_env` for the name of its environment variable. Use credentials from the same environment as the connection. Both tokens must be available to the Magento process. [eBay Taxonomy API](https://developer.ebay.com/develop/api/sell/taxonomy_api)
4. Choose a leaf category and use its localized aspect names and values. The check validates the marketplace, location, required aspects, supported choices, and item condition metadata. Check eBay’s requirements for categories that require regulatory, catalog, or shipping package information before choosing products. [eBay listing metadata](https://developer.ebay.com/develop/guides/buy/listing-metadata-guide)
5. Reserve each new SKU for this connector and confirm that it is unused in Seller Hub and other seller integrations. Set `reserved_sku` to `true` after that check. Keep other integrations and seller users from writing the SKU while creating it. The Inventory API can check inventory and offers created with that API. Seller Hub and Trading API listings require a separate merchant check, and eBay’s inventory write replaces an existing inventory record if a different integration creates one between the check and the write. [eBay Inventory API coverage](https://developer.ebay.com/support/knowledge-base/5210) · [eBay inventory writes](https://developer.ebay.com/api-docs/sell/static/inventory/managing-inventory-items.html)

In the existing `kramkit_feed_remote` eBay connection, set `listing_profile_id` to the creation profile ID when `profile_id` points to a separate price and inventory profile. Enable `allow_writes` and `allow_create` when you are ready to authorize listing writes. Use the connection’s normal `environment`, `marketplace` and `account` settings. Keep credential names in deployment settings and credential values in the environment.

## Map listing data

Map the SKU, title, plain-text description, primary public HTTPS image URL, condition, price, quantity, and availability. The selected row must be `in_stock` and have positive quantity. The price currency must match the connection marketplace. If a valid sale price exists, it becomes the fixed offer price. Additional images can be mapped as comma-delimited HTTPS URLs. The inventory title supports 80 characters, the escaped description supports 4,000 characters, and the listing can include up to 24 images. Optional GTIN, brand and manufacturer part number can come from the profile.

Set seller-wide listing values in the deployment connection’s `listing` object or in the profile’s `listing_data.defaults`. Use `listing_data.categories` to map source categories to eBay leaf categories and their shared aspects. Use `listing_data.skus` to supply or override values for a specific SKU. For example, a German-marketplace profile could use this data after replacing the sample IDs and values with its own.

```json
{
  "defaults": {
    "merchant_location_key": "warehouse-berlin",
    "fulfillment_policy_id": "101",
    "payment_policy_id": "202",
    "return_policy_id": "303"
  },
  "skus": {
    "KIT-0042": {
      "reserved_sku": true,
      "category_id": "12345",
      "aspects": {
        "Marke": "Example Goods",
        "Farbe": ["Blau"]
      }
    }
  }
}
```

If the listing mapping omits `category_id`, the profile row’s `category_id` is used. Map a category explicitly when the row carries a Magento category ID. The content language defaults to the marketplace locale. Canada also accepts `content_language` set to `fr-CA`. Aspect values can be a string or an array of strings. Provide every required aspect under its localized name, even when a brand, MPN, or GTIN is also mapped separately.

A row with condition `new` defaults to `NEW`. For other grades, set `condition_code` in the listing mapping or map the row’s `condition_code` to an eBay condition ID or Inventory API enum. For example, select `USED_GOOD` or `5000` for a row with condition `used`, after confirming that grade applies to the item and category. The selected condition must belong to the row’s condition group. Seller eligibility applies to the refurbished grades. Where appropriate, place additional item condition text in `condition_description` for grades that accept it. Categories requiring structured condition descriptors, calculated shipping packages, or additional regulatory or catalog payloads may require a different eBay listing workflow. [eBay condition values](https://developer.ebay.com/api-docs/sell/static/metadata/condition-id-values.html)

A child SKU from a Magento configurable product can be a separate eBay listing when the merchant sets `sell_variant_individually` to `true` and maps its variant values using `variant_aspects`. For example, `{"color":"Farbe","size":"Größe"}` maps the child row’s color and size to German eBay aspect names. Map all populated color, size, material and pattern fields for the child. Supply the specific child image, stock, title and price. If a configured aspect disagrees with the child row, planning stops. This workflow creates one eBay listing per selected child SKU. Grouped multi-variation eBay listings use eBay inventory groups and are outside this workflow. [eBay inventory groups](https://developer.ebay.com/api-docs/sell/static/inventory/inventory-item-to-offer.html)

## Check, advance and verify

Publish the Magento listing profile’s snapshot, then use the listing controls on that profile or the following commands. The example uses profile `42`, connection `ebay-de`, and SKU `KIT-0042`.

```bash
bin/magento kramkit:feed:listing plan 42 ebay-de --sku=KIT-0042
bin/magento kramkit:feed:listing check 42 ebay-de --sku=KIT-0042
bin/magento kramkit:feed:listing advance 42 ebay-de --sku=KIT-0042 --confirm=SHA256_FROM_REVIEW
bin/magento kramkit:feed:listing observe 42 ebay-de --sku=KIT-0042
bin/magento kramkit:feed:listing status 42 ebay-de --sku=KIT-0042
```

`plan` shows the offline command and `check` runs the read-only preflight. Replace `SHA256_FROM_REVIEW` with the confirmation for the reviewed step. `advance` performs one write after confirmation. After each write, use `observe` to read back the result. When observation reports `action_required`, review the next step with `plan` and use the new confirmation for `advance`. The three writes create inventory, create the offer, and publish. A confirmed publish response starts verification. The listing becomes `active` after eBay reports the expected offer and active listing with the matching SKU, marketplace, price, quantity and listing identifiers. `status` displays the recorded result without contacting eBay. [eBay offer lifecycle](https://developer.ebay.com/api-docs/sell/static/inventory/managing-offers.html)

An existing Inventory API inventory item or offer blocks creation. The connector also stops if the owned record disagrees with the reviewed plan. For `pending`, run `observe` to refresh the status. For `unconfirmed`, use `observe` to look for evidence and check Seller Hub using the same environment and account. If eBay received the publish request for a known offer ID, observation can verify the active listing after a lost response. A lost inventory or offer creation acknowledgement leaves ownership unresolved even if eBay shows a matching record. Resolve it using the seller dashboard or eBay support before taking any further action with that SKU. A rejection can contain an `ebay_rejected_` code followed by the eBay numeric error ID for troubleshooting.
