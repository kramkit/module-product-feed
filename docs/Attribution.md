# Feed sales attribution

Product Feed can connect a consented click on a published feed link to a later Magento order. The report shows deduplicated clicks, net merchandise revenue, gross profit and margin when costs are available, and return on ad spend when you supply measured spend for the same profile, store and period.

## Enable a profile

1. Choose an active store view with an HTTPS storefront. Its normal product URLs and checkout must use the same host. Install the module schema and keep Magento cron running.
2. Configure your consent manager to set a simple first-party cookie for the marketing or measurement category after opt-in. The cookie must be readable by both the storefront and PHP, available on the store's product, attribution and checkout paths, and removed or changed on withdrawal. Use a dedicated cookie that represents the shopper's choice for this store. Configure the value exactly as it appears in the browser.
3. Add deployment settings to `app/etc/env.php` using the numeric store view ID. Generate a dedicated 32-byte key with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` and keep it private.

   ```php
   'kramkit_feed_attribution' => [
       'enabled' => true,
       'signing_key' => 'REPLACE_WITH_64_HEXADECIMAL_CHARACTERS',
       'stores' => [
           1 => [
               'consent_cookie' => 'cmp_marketing',
               'consent_value' => 'granted',
           ],
       ],
   ],
   ```

4. Enable sales attribution on the feed profile and keep a compatible product landing link in its output layout. Generate and publish a full feed, then refresh the platform destination so it uses the new URLs. The URLs keep their storefront paths, campaign parameters and configurable option fragments.
5. Clear the Magento layout and full-page caches after enabling or changing storefront attribution settings. Deploy the module's static assets when using production mode. Verify that your theme executes Magento `data-mage-init` on product pages, and that your destination preserves the `kk_feed` query parameter.

Feed matching stops for a profile when you turn off its sales attribution or remove its publication. To switch off capture across the installation, set deployment `enabled` to `false`. Clear the layout and full-page caches and republish untagged links to remove attribution from future storefront links. If you rotate the signing key, regenerate and refresh opted-in feeds.

## Consent and the storefront

The product page makes a same-origin POST after a valid feed landing and consent. The capture endpoint independently verifies the store, origin, profile, signature, consent cookie and browser privacy signals. Global Privacy Control and Do Not Track signals suppress capture. The module stores an HTTPS-only, HTTP-only, host-only attribution cookie per store view and an expiring digest for the click lookup. Its report reads product and order financial fields without collecting customer names, email addresses, IP addresses, user agents, referrers, platform click IDs or payment details.

After your consent manager updates its cookie on a product page, dispatch this event so the module can honor that change without a reload. The server clears the browser lookup after withdrawal. Previously recorded aggregate counts and order attribution remain available for reporting.

```js
document.dispatchEvent(new Event('kramkit:feed:consent-changed'));
```

Individual click records are eligible for deletion after 30 days through Magento cron. Daily profile and store counts contain no browser token. Order records retain the feed profile, purchased product and originating click time for historical reports. Configure your general web and proxy logs according to your privacy policy because the public product URL contains the signed feed identifiers.

## Run a report

Select the inclusive UTC dates on which the clicks happened. The report can change as shoppers finish checkout or merchants cancel or refund their purchases. Supply a measured total from your ad platform only for the same profile, store and dates. Use a separate paid feed profile if the same products also appear in an organic destination. When the ad account uses a different currency, use a verified amount converted to the matching Magento base currency before supplying it.

```sh
bin/magento kramkit:feed:attribution 12 --from=2026-11-01 --to=2026-11-30 --spend=247.35 --currency=USD
```

Use `--store=2` to report on a historical store view after moving a profile. Omit both spend options when no measured total is available. Multi-currency reports keep each order's historical base currency separate. ROAS and profit after ad spend are undefined when all retained sales use currencies other than the supplied spend currency. Zero spend also leaves ROAS undefined.

## Read campaign spend from Meta Ads

Use a dedicated Meta Ads campaign and a dedicated feed profile for the same store view. Set the profile's Campaign ID (`utm_id`) to that Meta campaign ID, generate and publish the full feed, and use that publication for the campaign. Confirm that the campaign has no unrelated destinations or feed profiles so its total spend matches the scope of the report.

Give the merchant's Meta app a read-only reporting token with `ads_read` permission and access to the relevant ad account. Set the token in the Magento CLI process environment. Add the named source inside the `kramkit_feed_attribution` deployment settings, alongside `stores`.

```php
'spend_sources' => [
    'winter-ads' => [
        'enabled' => true,
        'type' => 'meta',
        'profile_id' => 12,
        'store_id' => 1,
        'account_id' => '123456789',
        'campaign_id' => '987654321',
        'currency' => 'USD',
        'first_day_utc' => '2026-11-01',
        'token_env' => 'KRAMKIT_FEED_META_ADS_TOKEN',
    ],
],
```

Set `first_day_utc` to the first UTC day when this profile was used exclusively for this campaign. Use completed UTC dates and a Meta ad account set to UTC with the same base currency as the Magento store. The command reads the account currency and time zone, then requests the campaign's full-period Insights spend in that currency. It stops if Meta supplies a different account, campaign, currency, date range, or a missing or paginated result. The command leaves credentials and customer-level data out of the report.

```sh
bin/magento kramkit:feed:attribution 12 --from=2026-11-01 --to=2026-11-30 --spend-source=winter-ads
```

Use the manual spend options if you have a verified total for the same UTC period and the API cannot supply it. Meta reporting references [Ads Insights API](https://developers.facebook.com/docs/marketing-api/insights/) and [Ad Account fields](https://developers.facebook.com/docs/graph-api/reference/adaccount/).

## How the totals are calculated

- A visit is counted once per browser, profile, store, and product in each fixed UTC half-hour interval. The latest eligible click on a product actually purchased gets credit for an order, within 30 days and in the same store view and browser. A configurable variant matches by its purchased variant ID. One profile and one matching product receive credit for each order.
- Net merchandise revenue is the matching line's base row subtotal after its allocated discounts, canceled quantity and Magento product refunds. It excludes sales tax, shipping, unrelated products, and order-level adjustments without a merchandise item allocation. Open orders contribute booked merchandise revenue. Fully canceled and fully refunded matching lines do not count as retained sales.
- Merchandise cost uses the positive unit cost recorded on the matching Magento order item, including the purchased child for configurable products. Gross profit subtracts the matching cost from net merchandise revenue. Gross margin divides gross profit by net merchandise revenue. If any retained line lacks a recorded positive cost, the report shows cost coverage and leaves merchandise cost, profit and margin undefined.
- ROAS divides net merchandise revenue by measured ad spend. Profit after ad spend subtracts the supplied spend from gross profit. Payment fees, fulfillment expenses, and overhead are outside these measures.

JavaScript, browser cookies, a first-party consent integration, and a browser checkout request containing those cookies are required. Some headless storefronts, cross-domain checkouts, multi-address orders, and server-side payment flows without the originating browser request require a separate integration. Platform reports may disagree because of different windows, consent coverage, conversion models, currency or dates.

Adobe Commerce platform references [Full-page cache private content](https://developer.adobe.com/commerce/php/development/cache/page/private-content) and [quote-to-order event](https://developer.adobe.com/commerce/php/tutorials/backend/copy-fieldsets).
