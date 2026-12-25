# Google Merchant Center promotions

Export selected Magento cart price rules as a UTF-8 tab-delimited file for online Shopping ads or free listings. Preview and export read Magento rules and create an operator-selected local file. You decide when to upload that file to Merchant Center. Use a promotions data source that matches the country and language of the storefront's active product data. [Google promotions data specification](https://support.google.com/merchants/answer/2906014) · [Register a promotions data source](https://support.google.com/merchants/answer/13421073)

## Preview a store view

```sh
bin/magento kramkit:feed:promotions preview --store=en_us
bin/magento kramkit:feed:promotions preview --store=en_us --after=50
bin/magento kramkit:feed:promotions preview --store=en_us --rule=24 --rule=38 --destination=free_listings
```

Use the actual `next_after` value for the next page. A preview shows up to 50 rules assigned to the store view's website. A selected rule that is missing or belongs to another website receives a skip reason. Candidates show the public checkout label, discount, dates, whether a code is required, and a signed `review` value for export. Coupon codes appear only in the approved file. The default destination is `shopping_ads`. Set `--destination=free_listings` for that destination and use the same destination for preview and export.

## Eligible rules

- Active sitewide rules available to guest shoppers and all customer groups that can shop on the website. Percent discounts use whole numbers from 5% through 99%. For a minimum purchase, use a single cart condition on `Subtotal` (`base_subtotal`) with the `equals or greater than` operator.
- Fixed discounts for the whole cart with a single qualifying native minimum subtotal strictly above the discount. Amounts and minimums require a supported base currency that is also the only available checkout currency for the store view. The exporter applies the minimum fixed amounts listed in Google's policies. [Google promotions policies](https://support.google.com/merchants/answer/2877565)
- A public automatic rule or a public manual primary coupon with no usage limit, customer limit or separate expiration. Short codes containing ASCII letters, digits, hyphens or underscores are supported. Codes and dates belong in their own feed fields. [Promotion title requirements](https://support.google.com/merchants/answer/13838102)
- An explicit start and end date within 183 days. The storefront timezone provides the offsets for the start of the first day and end of the last day, including a daylight-saving change when applicable. [Google promotions data specification](https://support.google.com/merchants/answer/2906014)
- A storefront rule label of up to 60 characters. Use a label in the target language that states the actual checkout savings and any minimum subtotal. The label is validated as plain, spreadsheet-safe text and used as the promotion title. [Google editorial requirements](https://support.google.com/merchants/answer/2877578)

Skip reasons cover customer groups and segments, item restrictions, complex cart conditions, unsupported action types, quantity and shipping rules, limited coupons, expired rules, and invalid labels. Rules for specific products, buy-one-get-one rules, shipping benefits and extension-defined conditions need a separate Merchant Center setup. The supported sitewide file uses `all_products`, so it requires the promotion to work for all products advertised by the matched data source. [Choose products for your promotions](https://support.google.com/merchants/answer/13421476)

## Export reviewed rules

Verify the discount in guest checkout against representative products in the target data source. Check the code, dates, currency, subtotal threshold and how the offer interacts with other cart rules. Review the label in the target language. Copy the exact `review` value from each candidate you wish to export.

```sh
bin/magento kramkit:feed:promotions export --store=en_us --destination=free_listings \
  --review='24:PASTE_SIGNED_VALUE_FROM_PREVIEW' \
  --confirm-public --file=/private/review/promotions.tsv
```

Repeat `--review` to export up to 50 rules. `--confirm-public` confirms that the selected offers and any coupon codes are intended for public use. Export checks each selected rule again and requires a fresh preview if eligibility or the exported content has changed. Choose a new `.tsv` or `.txt` file in a private directory outside the Magento public root. The file is created with owner-only permissions. Keep it private until you are ready to upload to the matching Merchant Center promotions data source. [Upload a promotions data source](https://support.google.com/merchants/answer/13421073)
