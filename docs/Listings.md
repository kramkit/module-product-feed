# Create and verify marketplace listings

Start with one seller, one store view and one SKU. Local publication approves a specific set of Magento data. Each subsequent seller write requires separate authorization. Creating an offer may publish a real listing, allocate inventory or incur fees. Use a test environment where the provider supports it. Obtain seller approval before any production pilot.

| Creation profile | Workflow | Seller requirements |
| --- | --- | --- |
| `amazon_listing` | Match an ASIN or contribute a new product, check restrictions and preview the payload, submit the offer and verify buyability. | [Amazon US](USListings.md) |
| `ebay_listing` | Check policies and category aspects, create inventory, create the fixed-price offer and publish it. Verify the listing and offer IDs. | [eBay](EbayListings.md) |
| `walmart_listing` | Match a product or set up an item using a validated feed. Track the item result and separately allocate ship-node stock when needed. | [Walmart US](USListings.md) |
| `allegro_listing` | Match the product or supply catalog parameters, verify an inactive draft and request activation. | [Allegro](EUListings.md) |
| `kaufland_listing` | Check seller storefronts, resolve a product by EAN or contribute product data, wait for acceptance and create the seller unit. | [Kaufland](EUListings.md) |

The scope is one seller SKU at a time. Review the linked conditions, category, currency, delivery and fulfillment restrictions. A Magento configurable parent does not create a marketplace variation family. Keep the SKU reserved for the connector through final readback. Providers with replacement or upsert endpoints can accept a competing write between the duplicate check and submission. Stop other writers for the pilot SKU. An external offer, an unclear response or an unverified account requires seller review.

## Prepare the profile

1. In **Catalog → Inventory → Product Feeds and Catalog Audit**, choose a store and a **Create a listing** template. Use JSON Lines with the default layout. Keep both intervals off for the first trial. Set a narrow SKU prefix and the correct item condition. Supply identifiers, localized product text and a publicly accessible HTTPS image.
2. Map `quantity` to the maximum whole units assigned to this channel. The module forces manual approval, strict checks, in-stock offers and a cap based on Magento's managed website stock. Before each write the module re-evaluates the exact product against the approved fields and checks the allocation again. If the SKU becomes ineligible or catalog data changes, correct the source and approve a fresh publication. Inspect any partially created resources in the seller account before continuing. Use a separate allocation for each seller. A stock check does not reserve units or coordinate sales across channels.
3. Open **New listing attributes and seller policies**. Use the provider guide for the account-specific identifiers. The example below illustrates an eBay category and one reviewed SKU. Replace all example values. Confirm the SKU reservation separately for every product.
4. Save, preview the exact child SKU, audit the selection, generate and approve the candidate. Confirm the price after discounts, currency, shipping, returns and quantity. Keep the snapshot fresh. A changed revision, damaged file or blocked [pilot](Pilot.md) prevents new submissions.

```json
{
  "defaults": {
    "merchant_location_key": "warehouse",
    "fulfillment_policy_id": "101",
    "payment_policy_id": "202",
    "return_policy_id": "303"
  },
  "categories": {
    "123": {"category_id": "123", "aspects": {"Brand": "{{brand}}"}}
  },
  "skus": {
    "ITEM-001": {"reserved_sku": true}
  }
}
```

The profile's `listing_data` is a JSON string of up to 256 KiB. The order of precedence is the deployment's `listing` defaults, profile `defaults`, the exact mapped `category_id` and finally the exact case-sensitive SKU. Nested objects merge. Lists replace older lists. Placeholders such as `{{brand}}` and `{{size}}` take their value from the approved source row. Missing facts stop the command. Keep credentials, buyer information and private keys out of profiles, plans and batch files. Authorized staff can review product data in profile revisions and in the listing journal.

## Connect and authorize

Add the account to `kramkit_feed_remote` in `app/etc/env.php`. Use the credential environment variables in the provider guide. The example connects an eBay sandbox seller to a creation profile numbered 12 and an optional price and stock profile numbered 14.

```php
'pilot_ebay' => [
    'enabled' => true, 'type' => 'ebay', 'account' => 'test-seller',
    'environment' => 'sandbox', 'marketplace' => 'EBAY_DE',
    'profile_id' => 14, 'listing_profile_id' => 12,
    'token_env' => 'SELLER_EBAY_TOKEN', 'taxonomy_token_env' => 'EBAY_APP_TOKEN',
    'allow_writes' => false, 'allow_create' => false,
    'observe_listings' => false, 'automatic' => false,
],
```

For a creation-only trial set `profile_id` to 12 and omit `listing_profile_id`. Leave `automatic` off. Keep the account name, seller credentials and marketplace consistent. A new seller requires its own connection. Refresh Magento configuration and restart long-running consumers after deployment changes.

Grant the **Create and Publish Marketplace Listings** permission together with View, Manage and Publish for the Admin workflow. In **Marketplace listings**, select the exact SKU. **Check seller requirements** runs the initial seller checks. **Review command** shows the account, approved run, next action, plan and prior receipt. Enable `allow_writes` and `allow_create` only for an approved pilot. Confirm the displayed details, then choose **Submit one approved step**. Use **Refresh seller status** after each step. **View history** reads local records only. CLI access is governed by operating system permissions.

## Run the same workflow by CLI

```sh
bin/magento kramkit:feed:listing plan 12 pilot_ebay --sku=ITEM-001
bin/magento kramkit:feed:listing check 12 pilot_ebay --sku=ITEM-001
bin/magento kramkit:feed:listing advance 12 pilot_ebay --sku=ITEM-001 --confirm="$REVIEWED_DIGEST"
bin/magento kramkit:feed:listing observe 12 pilot_ebay --sku=ITEM-001
bin/magento kramkit:feed:listing status 12 pilot_ebay --sku=ITEM-001
```

`plan` and `status` work offline. `check` contacts the seller service and can transmit the proposed catalog facts for validation. Amazon uses validation preview mode. Inspect the proposed command before assigning its current `confirm` value to `REVIEWED_DIGEST`. The digest binds the seller destination, profile, run, exact command and previous state. It is a change detector. The deployment flags and operator permissions authorize access.

| Result | Next step |
| --- | --- |
| `planned`, `ready` | Review the command and the account. An approved `advance` performs at most one seller mutation. |
| `submitting`, `pending` | Wait for the seller and use `observe`. A submission receipt alone cannot complete creation. |
| `action_required` | Run `plan` again. Review the next operation and approve its new digest. |
| `unconfirmed` | Check the seller account and operation history. Use `observe`. An uncertain submission cannot be replayed by repeatedly pressing Submit. |
| `conflict`, `rejected` | Reconcile the existing offer or fix the rejected data. Review any partial inventory or draft directly in the seller account. Rebuild and approve a corrected publication before considering a new command. |
| `active` | An independent read verified the seller result, identity, price and quantity. Preserve the receipt. Further observations compare the seller with the original creation values. |
| `blocked`, `skipped` | Review the reported reason and current local status. A failed batch can contain earlier successful steps. |

For a batch use `--file=/private/selected.json` in place of `--sku`. Supply a JSON list such as `[{"sku":"ITEM-001"},{"sku":"ITEM-002"}]`. A write batch needs the reviewed `confirm` in every entry. Keep each file under 64 KiB and select up to 20 unique SKUs. Validation of the full selection precedes writes. Seller operations are independent. The command stops starting new items after 90 seconds. It returns 0 for a successful plan, initial validation or verified completion, 2 for outstanding steps and 1 for a failure or uncertain outcome.

## Observe and maintain

Set `observe_listings` to true for scheduled readback. Magento cron checks up to five due records per connection in a pass, respects retry delays and stops scheduling an operation after 16 observations. Use manual observation afterwards. Automatic checks never authorize the next write. The journal stores the last 25 transitions and the latest command and receipt for each seller and SKU. Deleting a profile removes its local journal and leaves remote listings in place. Retain the profile and export important receipt details before decommissioning it. Removing a local file or rolling back a feed cannot undo a seller transaction.

To keep verified creations current, create a separate [price and stock profile](Marketplaces.md) for the same store and marketplace. Set its ID in `profile_id` and keep the creation profile in `listing_profile_id`. In the update profile set **Update verified listings from this seller connection** (`listing_source`) to `pilot_ebay`. Leave `marketplace_id` unmapped, include all stock states, map the quantity cap and run an audit. Only exact SKUs verified for this seller, creation profile and store are included. The generator pulls the eBay or Allegro offer ID or the Kaufland unit ID from the receipt. Amazon and Walmart use seller SKUs. A change of destination blocks transmission of the old snapshot.

Check the first update with a single SKU. Keep `allow_create` off after onboarding. Enable scheduled price and stock updates separately after testing. Missing products are excluded from the update file. To stop a sale, verify a zero allocation or take the appropriate action in the seller portal. This workflow excludes order import, automated listing deletion, payment and fulfillment.
