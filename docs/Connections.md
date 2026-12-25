# Catalog connections and file delivery

Remote delivery is opt-in. Add connection settings to Magento’s deployment configuration, `app/etc/env.php`. Use a distinct destination for each connection. Set `enabled` to `true` to allow CLI operations and set `automatic` to `true` to let Magento cron process it. Use PHP booleans. The configuration and credentials must be available to the CLI and cron user. Only a deployment administrator should choose remote destinations.

Publish a fresh feed after installing this version. The API payload uses the canonical fields selected for output. Renaming file columns does not rename API fields. Include the channel’s required data and verify the result on a small approved sample. A connection uses the profile’s accepted publication and verifies the artifact checksum before processing it. A blocked generation leaves the last accepted publication in use. The worker leaves existing remote items in place when a SKU drops out of the accepted snapshot.

## Check a single offer

Run the [publication pilot](Pilot.md) before using the network. Keep automatic delivery off during a trial. For Google, Meta and the [seller APIs](Marketplaces.md), `plan` reads the full approved snapshot and prints the command for one SKU. The output can contain private catalog data. `verify` reads current remote values. Neither operation writes to the destination.

```sh
bin/magento kramkit:feed:remote plan 4 merchant-de --sku='COAT-1042'
bin/magento kramkit:feed:remote verify 4 merchant-de --sku='COAT-1042'
```

Only after confirming the account and the intended write, run `bin/magento kramkit:feed:remote sync 4 merchant-de --sku='COAT-1042'`. The command stages the whole approved snapshot and restricts submission to this SKU. A later unscoped sync or cron worker may submit the rest. For Meta, poll the existing batch with `reconcile`. Allow time for asynchronous review and run `verify` again. A successful submission and final acceptance are separate events. The verification compares commercial fields and the returned review state. Google also checks the data source. A pending or missing review returns `review_unconfirmed` and a nonzero exit status. A rejection or a price or availability difference returns `different`. Check the actual destination countries and listing eligibility in the account.

See [export repairs](Repair.md) for the optional Google recovery mechanism.

## Google Merchant API

Enable the Merchant API in a registered Google Cloud project. Create a **primary API** product data source in Merchant Center. Give the Google identity access to the Merchant Center account. Grant the Performance and insights role if it will fetch performance reports. The connection supports Google Shopping, apparel, unit pricing, certification and Google assortment profiles. The [product attributes schema](https://developers.google.com/merchant/api/reference/rest/products_v1/ProductAttributes) defines the typed product and shipping measurements, fulfillment labels and handling times. Including `cost_of_goods_sold` in a custom Google primary layout also sends this private cost to the configured account. Review access before using it. Deliver supplemental sources and local or regional inventory as files.

Add this entry within the top-level `kramkit_feed_remote` array.

```php
'merchant-de' => [
    'enabled' => true,
    'automatic' => true,
    'profile_id' => 4,
    'type' => 'google',
    'account' => '123456',
    'source' => '789012',
    'language' => 'de',
    'label' => 'DE',
    'client_id_env' => 'PRODUCT_FEED_GOOGLE_CLIENT_ID',
    'client_secret_env' => 'PRODUCT_FEED_GOOGLE_CLIENT_SECRET',
    'refresh_token_env' => 'PRODUCT_FEED_GOOGLE_REFRESH_TOKEN',
],
```

Use one authorization method. The OAuth refresh token requires the `https://www.googleapis.com/auth/content` scope. For a short-lived token already issued by your credential manager, replace the three refresh settings with `'token_env' => 'PRODUCT_FEED_GOOGLE_ACCESS_TOKEN'` and maintain token rotation outside Magento. To use Google Application Default Credentials, install `google/auth`, remove the OAuth settings, and provision the credentials in the Magento CLI and cron environment. Keep Google credential files outside the Magento web root. Dedicate the configured language and feed label to this profile. Google can move an existing product input to another data source if the offer ID, language and feed label overlap.

The worker uses Google’s upsert API and periodically refreshes unchanged accepted offers around day 21. Per-SKU status shows current price and availability alignment, country counts by destination and issue codes when the processed product is available. Review policy information in Merchant Center.

- [Google product input insertion and replacement](https://developers.google.com/merchant/api/reference/rest/products_v1/accounts.productInputs/insert)
- [Set up access to the Google Merchant API](https://developers.google.com/merchant/api/guides/quickstart)
- [Manage products in Google Merchant Center](https://developers.google.com/merchant/api/guides/products/add-manage)
- [Query Google Merchant API performance](https://developers.google.com/merchant/api/guides/reports/performance-reports)

## Meta Catalog API

Create or select a Meta retail product catalog. Assign the catalog to a system user through your Meta Business account and issue a token with the catalog management permissions. Keep the token in the process environment. The connection supports Meta Catalog, Meta Catalog Apparel and Meta assortment profiles. Meta localization handoffs remain file-based.

```php
'commerce-de' => [
    'enabled' => true,
    'automatic' => true,
    'profile_id' => 5,
    'type' => 'meta',
    'catalog' => '1234567890',
    'version' => 'v27.0',
    'token_env' => 'PRODUCT_FEED_META_TOKEN',
],
```

The worker submits `PRODUCT_ITEM` updates by content ID with upsert enabled. A batch may be accepted before item validation finishes. The worker keeps the returned handle until it can apply the per-SKU result. A `pending` item is awaiting processing. Use `reconcile` for the current remote item or to check a batch that remains `unconfirmed`. Review the warning or error code in Commerce Manager. Remote verification reports price, stock, review and visibility. Dedicated catalog ownership avoids edits from other integrations overwriting the same SKU. Confirm optional field removal and campaign behavior in a test catalog, especially when migrating products managed by another integration.

- [Meta Graph API version history](https://developers.facebook.com/docs/graph-api/changelog/)
- [Meta Catalog Batch API](https://developers.facebook.com/documentation/ads-commerce/commerce-platform/catalog/batch-api)
- [Meta Product Item reference](https://developers.facebook.com/docs/graph-api/reference/product-item/)

## Deliver the accepted file

A file connection can use any supported profile format. Format and SKU mappings come from the profile. For [explicit FTPS](Ftps.md), `https`, `sftp` and `s3`, set the same `enabled`, `automatic` and `profile_id` options as in the catalog examples. Listen on a private destination or use a recipient that controls read access. Make sure the recipient’s import settings treat missing rows as intended for their business.

| Type | Deployment settings | Transfer behavior |
| --- | --- | --- |
| `https` | `url` and optional `token_env` | HTTPS PUT with the raw feed body, a matching content type and an optional bearer token. Use a URL without credentials, query or fragment. TLS is verified. Redirects fail. |
| [ftps](Ftps.md) | Host, username, password environment reference and run-specific path | Requires explicit TLS on both channels and a server that supports size checks and rename. |
| `sftp` | `host`, `username`, `host_fingerprint`, `private_key_env`, `path`, optional `port` and `passphrase_env` | Public-key login after verifying a pinned OpenSSH SHA256 host fingerprint. The key environment variable contains an absolute file path. Use file mode `0600`. A successful temporary upload is renamed in the destination directory. Use a path such as `/feeds/profile-4-{run}.{ext}`. Files with the same run name can be reused if the content is identical. |
| `s3` | `bucket`, `region`, `key` | AWS SDK over HTTPS, using its standard credential chain and server-side AES256 encryption. Grant `s3:PutObject` to the required key or prefix. Treat the upload as private and control any read access through the bucket policy. |

Use `{run}` for the published run ID and `{ext}` for the file extension in the destination path or object key. An SFTP path must have `{run}` so every run has its own filename. A stable URL or S3 key replaces the previous complete file. Keep an SFTP directory retention policy on the receiving side. For S3 use a bucket name without dots for virtual-hosted TLS compatibility.

## Operations

```bash
bin/magento kramkit:feed:remote baseline 4 merchant-de
bin/magento kramkit:feed:remote status 4 merchant-de
bin/magento kramkit:feed:remote status 4 merchant-de --sku='COAT-1042'
bin/magento kramkit:feed:remote reconcile 4 merchant-de --sku='COAT-1042'
bin/magento kramkit:feed:remote retry 4 merchant-de --sku='COAT-1042'
bin/magento kramkit:feed:remote insights 4 merchant-de --from=2026-11-01 --to=2026-11-30
```

`baseline` queues every accepted offer for delivery or forces another file upload. `sync` processes one work slice. With automatic delivery disabled, repeat `sync` to drain a large baseline or wait for pending batches. With automatic delivery enabled, Magento cron runs a work slice every minute and gives pending price, sale and stock changes priority over the baseline. Use a profile publication interval of five minutes for timely changes, and keep Magento inventory and price indexes current. Actual delivery time depends on publication, catalog size, upstream rate limits and remote processing. Verify delivery with per-SKU status instead of timing alone.

A rollback to an older local publication puts automatic file and catalog delivery on hold. Review the rollback, then use `baseline` explicitly if the older publication should be sent to the remote destination. A later new publication can resume normal delivery. A catalog baseline still uses upserts and preserves SKUs missing from the snapshot.

Temporary transport and quota failures are retried with backoff, respecting any retry interval returned by the destination. `retry` clears a connection failure after you fix its cause and requeues rejected offers in the current snapshot. A changed offer also receives another attempt after a previous item rejection. An unresolved Meta handle remains in the ledger for explicit `reconcile`. CLI records include safe issue codes and timestamps. Google reports group impressions, clicks and click-through rate by SKU and marketing method for the connected Merchant Center account. A report is capped at 20,000 rows and indicates when it is truncated.

To remove one previously synchronized SKU, verify that the latest accepted publication no longer contains it. Stage that run and confirm the exact SKU again on the CLI.

```bash
bin/magento kramkit:feed:remote delete 4 merchant-de --sku='COAT-1042' --confirm-sku='COAT-1042'
```

Wait for Meta to finish processing an accepted deletion and check with `reconcile`. An accepted deletion can take several minutes to disappear from a processed catalog. If a later publication includes the same SKU, it is eligible to be sent again. Magento cron never initiates deletions.
