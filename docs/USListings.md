# Create seller-fulfilled listings in the United States

Use `amazon_listing` and `walmart_listing` for Amazon US and Walmart Marketplace US. Set the listing profile to a USD store view. Use JSON Lines, strict publication, manual publication approval, and the Magento salable-stock limit. Publish the approved profile with the exact seller SKU, product content, condition, price, in-stock availability, and an allocated positive quantity. A valid sale price becomes the marketplace selling price.

Start with the seller connection from [US marketplace price and stock](USMarketplaces.md). Set `listing_profile_id` to the listing profile if it differs from `profile_id`. `allow_writes` and `allow_create` must both be `true` before `advance` can submit a listing or its stock. Keep creation disabled during `plan` and `check` trials. In the listing profile’s JSON settings, provide shared `defaults`, category-specific settings under `categories`, and individual overrides under `skus`. Credentials stay in the seller connection and its secret environment variables.

## Amazon

For an existing Amazon catalog product, supply `mode: match` and the exact ASIN. When the profile includes a GTIN, Amazon’s catalog lookup must associate it with that ASIN. Amazon checks ASIN and condition eligibility for the seller. The resulting offer targets the United States and uses merchant fulfillment `DEFAULT`.

```json
{
  "skus": {
    "EXAMPLE-01": {"mode": "match", "asin": "B000TEST01"}
  }
}
```

Use `mode: new` for a standalone product with a valid GTIN and no existing Amazon catalog match. Select the exact Amazon `product_type`. The profile sends the GTIN, title, description, images, available brand and bullet copy, condition, price, and quantity. Add the remaining product-type attributes in native Amazon format under `attributes`. New articles use `new_new`. For a used or refurbished profile row, supply the exact `condition_type` available to the seller.

```json
{
  "skus": {
    "EXAMPLE-02": {
      "mode": "new",
      "product_type": "LUGGAGE",
      "attributes": {
        "manufacturer": [{"value": "Example Brand", "marketplace_id": "ATVPDKIKX0DER"}]
      }
    }
  }
}
```

Retrieve the complete requirements for your product type. The attribute above illustrates the shape of seller inputs and the selected schema may require more data. The check requests the seller’s product-type definition and uses `VALIDATION_PREVIEW` to validate the payload without creating a listing. The connector checks again for the exact SKU before submitting the actual listing. Use exclusive ownership of the seller SKU during this process because Amazon’s create endpoint can also replace a listing and does not provide an atomic create-only option. A submission is `active` only after Amazon marks it `BUYABLE` and a separate read confirms its ASIN, condition, live retail price, and merchant fulfillment quantity. A new catalog item also needs its submitted GTIN confirmed under that ASIN.

- [Amazon listing workflow](https://developer-docs.amazon/sp-api/docs/building-listings-management-workflows-guide)
- [Amazon product type definitions](https://developer-docs.amazon/sp-api/docs/product-type-definitions-api)
- [Amazon listings submission examples](https://developer-docs.amazon/sp-api/docs/submit-listings-data)
- [Amazon listing eligibility](https://developer-docs.amazon/sp-api/reference/getlistingsrestrictions)

## Walmart Marketplace

Supply a valid GTIN and a positive `shipping_weight` in pounds for both modes. This connector creates items in `New` condition. For a matching offer set `mode: match` and select the current seller-supported `MP_ITEM_MATCH` schema version. The publication check looks for the GTIN in the seller’s catalog and checks that Walmart’s catalog search identifies an offer match.

```json
{
  "skus": {
    "EXAMPLE-03": {
      "mode": "match",
      "spec_version": "5.0.20260607-22_38_54-api",
      "shipping_weight": 1.5
    }
  }
}
```

For a new product use `mode: new` and the current seller-supported `MP_ITEM` version. Choose the exact Walmart `product_type` and place any remaining native attributes under `orderable` and `visible`. The profile sends the seller SKU, GTIN, price, shipping weight, condition, selected product type, title, description, images, and available brand and feature copy. Download the relevant specification before filling in category-dependent shipping dimensions, compliance declarations, warranty, and any required product attributes.

```json
{
  "skus": {
    "EXAMPLE-04": {
      "mode": "new",
      "spec_version": "5.0.20260829-12_49_39-api",
      "shipping_weight": 1.5,
      "product_type": "Cooking Aprons",
      "visible": {"has_written_warranty": "No", "isProp65WarningRequired": "No"}
    }
  }
}
```

The module checks the assembled payload against the schema returned by Walmart Get Spec. Review the version in Seller Center before publication. After the feed is processed successfully for the exact SKU, verify the catalog item before advancing the stock step. `advance` submits the absolute stock quantity to your configured seller ship node, using the same allocation as the approved profile. `observe` checks the catalog item’s `PUBLISHED` and `ACTIVE` states, WPID, GTIN, price, and exact node’s input quantity. Walmart may take several hours to process an item or review it for compliance.

- [Walmart item spec versions](https://developer.walmart.com/us-marketplace/docs/item-spec-versioning-and-diff-reporting)
- [Walmart catalog match](https://developer.walmart.com/us-marketplace/docs/create-an-offer-for-an-existing-walmart-item)
- [Walmart full item setup](https://developer.walmart.com/us-marketplace/docs/create-a-new-item-full-item-setup)
- [Walmart Get Spec](https://developer.walmart.com/us-marketplace/reference/getspec)
- [Walmart feed item status](https://developer.walmart.com/us-marketplace/docs/feed-item-status-api)

## Run and verify the approved SKU

Use the profile ID, connection name, and approved SKU from your deployment. `plan` works offline. `check` contacts the seller API for duplicates, eligibility, and validation. Review the destination and offer details and use the `confirm` digest from the current command output before a write.

```bash
bin/magento kramkit:feed:listing plan 12 amazon-us --sku='EXAMPLE-01'
bin/magento kramkit:feed:listing check 12 amazon-us --sku='EXAMPLE-01'
bin/magento kramkit:feed:listing advance 12 amazon-us --sku='EXAMPLE-01' --confirm="$DIGEST"
bin/magento kramkit:feed:listing observe 12 amazon-us --sku='EXAMPLE-01'
```

Use the same commands with the Walmart connection. If Walmart reports `action_required`, inspect the stock step with `plan` and approve that new digest with `advance`. Use `observe` to refresh `pending` or `unconfirmed` results, and `status` to read the saved receipt. After an interrupted submission without a usable receipt, check the seller portal before considering any new listing activity for that SKU. The connector holds the uncertain command for readback.
