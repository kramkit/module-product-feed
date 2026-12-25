# Create listings on Allegro and Kaufland

Use an `allegro_listing` or `kaufland_listing` profile for new seller listings. Publish the selected SKU through the listing profile and allocate a positive quantity to the marketplace. Include the canonical SKU, title, description, image URL, condition, price, quantity, availability and GTIN. A valid sale price takes precedence over the regular price. Use the selected market's currency, language and product data. Product images must be publicly accessible over HTTPS.

Start with the [seller connection settings](EUMarketplaces.md). Set `listing_profile_id` to the accepted listing profile. The connection's `profile_id` remains the existing price and stock profile when those profiles are separate. Set `allow_writes` and `allow_create` to `true` when you are ready to run the approved steps. Supply additional merchant configuration under the connection's `listing` entry or in the profile's listing data for the relevant category or SKU. Store seller credentials in the process environment as configured for the original connection.

## Allegro

Use the account's base marketplace and its currency. The listing profile needs the leaf `category_id` and a valid GTIN. The API authenticates the seller with the `allegro:api:profile:read`, `allegro:api:sale:offers:read` and `allegro:api:sale:offers:write` scopes. The connector searches the seller's offers by `external.id`, then searches the shared product catalog by GTIN. If a GTIN matches several catalog entries, set `catalog_product_id` to the reviewed product's UUID. Confirm the catalog product and Magento SKU represent the same item.

The seller configuration requires the assigned `shipping_rates_id`, dispatch `location`, and a category-specific `offer_parameters` list. Use the vendor metadata for the category's condition and other mandatory offer parameters. Confirm that the chosen condition parameter corresponds to the product's canonical condition. Each parameter uses its Allegro `id` and exactly one of `values`, `valuesIds`, or `rangeValue` with `from` and `to`. The following values illustrate the structure. Replace them with the IDs and values configured for the seller and product.

```json
{
  "shipping_rates_id": "12345678-1234-4123-a123-123456789123",
  "location": {
    "countryCode": "PL",
    "city": "Warsaw",
    "postCode": "00-001",
    "province": "MAZOWIECKIE"
  },
  "offer_parameters": [
    {"id": "11323", "valuesIds": ["11323_1"]}
  ],
  "return_policy_id": "92345678-1234-4123-a123-123456789123"
}
```

Use `return_policy_id`, `implied_warranty_id`, or `warranty_id` when the seller policy or category requires them. Supply `responsible_person_id`, `responsible_producer_id`, and `safety_information` where applicable. The contacts use IDs from the seller account. Safety information is plain text in the offer language.

For a GTIN without a catalog match, supply the category's `gtin_parameter_id` and any required `product_parameters` under the product's listing data. The connector fills the mapped GTIN parameter from the row. Include the other required category attributes in `product_parameters`. The connector verifies that the category allows product creation, then submits those details as part of the draft offer. Review the underlying product information before approving this step.

The first advance creates an inactive draft. Use `observe` until the draft and its price, quantity, and catalog association are confirmed. A verified draft returns `action_required`. Generate and confirm a new plan to request publication. The connector uses the asynchronous operation endpoint when Allegro provides an operation ID. Continue observing until the independently read offer is `ACTIVE` and matches the intended values.

- [Allegro REST API reference](https://developer.allegro.pl/documentation)
- [Allegro product offers and catalog matching](https://developer.allegro.pl/tutorials/jak-jednym-requestem-wystawic-oferte-powiazana-z-produktem-D7Kj9gw4xFA)
- [Allegro offer editing and asynchronous operations](https://developer.allegro.pl/tutorials/jak-zarzadzac-ofertami-7GzB2L37ase)

## Kaufland

Use the selected seller storefront, with an EAN of 13 or 14 digits. Set `shipping_group_id` to the seller's numeric shipping group. Set `handling_time` in working days or supply canonical `lead_time`. Provide `warehouse_id` when the account requires an explicit warehouse. Optional `vat_indicator` uses the storefront's configured Kaufland VAT indicator. New condition maps to `NEW`. For used or refurbished goods, supply the marketplace's exact graded `condition_code` in the profile or the listing configuration.

```json
{
  "shipping_group_id": "2200",
  "handling_time": 2,
  "warehouse_id": "8403",
  "category": "Winter coats",
  "product_attributes": {
    "manufacturer": ["Example supplier"],
    "material": ["Cotton"]
  }
}
```

The connector can use an eligible Kaufland catalog product matching the EAN and storefront. For a new catalog product, configure `category` with the localized leaf category name and supply its required `product_attributes` as arrays of values. The connector sends the canonical title, description, images and EAN. Use the storefront's corresponding locale, such as `de-DE` for Germany or `de-AT` for Austria. These defaults can be stated explicitly as `locale` in the seller configuration. Product data import can require seller-side review. After the import reports success and the product appears in the catalog, `observe` returns `action_required` for unit creation.

Creating a unit with positive stock can make it live directly. The connector signs the requests and checks for the seller SKU across the account's available storefronts immediately before creating. It reads the resulting unit again and verifies the seller SKU, product, storefront, price, stock and `is_live`. If Smart Pricing changes the effective customer price, verification reports the discrepancy. Use the Seller Portal to check any documentation, product data or policy requirements that prevent the unit from going live.

Kaufland can update an existing unit if another system submits the same seller SKU concurrently. Its unit list can also take several minutes to show a new unit, and Kaufland can link stock across storefronts. Dedicate the reviewed SKUs to this listing workflow while it runs. An interrupted create without an acknowledged unit ID stays unconfirmed and requires seller review.

- [Kaufland Seller API product data and status](https://sellerapi.kaufland.com/?page=product-data)
- [Kaufland Seller API inventory and live status](https://sellerapi.kaufland.com/?page=inventory)
- [Kaufland Seller API request signing](https://sellerapi.kaufland.com/?page=rest-api)
- [Kaufland Seller API Playground](https://sellerapi.kaufland.com/?page=playground)

## Run and verify a test listing

The following uses an Allegro Sandbox connection. Use the corresponding profile ID and connection name for a Kaufland Playground listing. Confirm that test credentials and target data belong to the selected environment.

```bash
bin/magento kramkit:feed:listing plan 24 allegro-pl-test --sku='COAT-1042'
bin/magento kramkit:feed:listing check 24 allegro-pl-test --sku='COAT-1042'
bin/magento kramkit:feed:listing advance 24 allegro-pl-test --sku='COAT-1042' --confirm='<current-plan-digest>'
bin/magento kramkit:feed:listing observe 24 allegro-pl-test --sku='COAT-1042'
bin/magento kramkit:feed:listing status 24 allegro-pl-test --sku='COAT-1042'
```

`plan` reviews the accepted snapshot, and `check` verifies that the destination can proceed. Paste the current confirmation digest into `advance`. Each confirmed advance permits one mutation. For `pending`, observe again after the indicated check time. For `action_required`, run `plan` and review the new digest before advancing the next step. `active` means a separate read verified publication and the approved commercial data. Retain the returned `offer_id` for the price and stock profile's per-SKU marketplace mapping.

For a conflict or an unconfirmed result, review the operation receipt and locate the seller SKU in the marketplace portal. A read without a recorded creation acknowledgement cannot establish ownership of another offer or unit. Preserve the remote listing until the identity and outcome are clear.
