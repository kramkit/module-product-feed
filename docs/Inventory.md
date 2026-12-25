# Google Merchant inventory pilot

Use the CLI to plan, send, and verify a single Merchant API v1 inventory record for one exact SKU at one store or region. The default command prepares a plan from local Magento data. The optional write requires deployment opt-in and a reviewed plan for the current publication. There is no scheduled inventory delivery.

## Configure the pilot

1. Set up the Google Merchant Center store or region and make sure the exact product already exists in the Merchant Center account, language, feed label, and data source assigned to the [Google connection](Connections.md).
2. Use a separate feed profile with the `google_local_inventory` or `google_regional_inventory` template. Map the exact store code or region ID and any submitted availability to a location-specific source. Map physical quantity explicitly if sending it for a local store. For a regional price-only override, use a layout that omits availability.
3. Generate and publish the inventory profile. Approve it if the profile requires review. It must pass the [local publication pilot](Pilot.md) for the current revision.
4. In the existing enabled Google connection's deployment configuration, set `inventory_writes` to a map of permitted inventory profile IDs to lists of exact permitted locations. Keep the existing Google credentials and primary data-source settings in place. The inventory command uses those deployment settings directly, independent of the connection's automatic-delivery flag.

```php
'inventory_writes' => [
    24 => ['Store17'],
    25 => ['South22'],
],
```

Store codes and region IDs are case-sensitive. Use the alphanumeric form of each identifier. Local store codes may have up to 64 characters and regional IDs must have 2–100 characters. Local inventory accepts in-stock, out-of-stock, limited-availability, and on-display-to-order states. Regional availability uses in-stock or out-of-stock. [Store-code requirements](https://support.google.com/merchants/answer/13869896) · [Regional setup](https://support.google.com/merchants/answer/16786149) · [Local attribute reference](https://developers.google.com/merchant/api/reference/rest/inventories_v1/accounts.products.localInventories) · [Regional attribute reference](https://developers.google.com/merchant/api/reference/rest/inventories_v1/accounts.products.regionalInventories)

## Review the exact plan

```sh
bin/magento kramkit:feed:inventory 24 google_catalog 'KIT-27' Store17
```

The command reads the verified inventory snapshot and selects the exact SKU and location. A `planned` result lists the current run, target, inventory attributes, and `approval_sha256`. Check each field before continuing. Prices and sale periods come from the selected publication row. A local record without a mapped quantity omits quantity. A location-specific availability mapping is required for any availability the command sends.

## Apply and read back

Repeat the SKU and reviewed run ID and supply the approval digest from the plan.

```sh
bin/magento kramkit:feed:inventory 24 google_catalog 'KIT-27' Store17 \
  --apply --confirm-run "$RUN_ID" --confirm-sku 'KIT-27' --confirm-plan "$PLAN_SHA256"
```

The command checks the processed Google product and its data source, then reads the current record at that exact location. Google replaces the inventory record for a matching location on insert. The command blocks replacement when the existing record has fields absent from the plan and skips the insert when the existing attributes already match. Avoid running a separate inventory writer for the same product and location while applying a plan. [Processed product lookup](https://developers.google.com/merchant/api/reference/rest/products_v1/accounts.products/get) · [Local insert](https://developers.google.com/merchant/api/reference/rest/inventories_v1/accounts.products.localInventories/insert) · [Regional insert](https://developers.google.com/merchant/api/reference/rest/inventories_v1/accounts.products.regionalInventories/insert)

Only matching data from the location-specific inventory listing produces `verified`. A successful insert followed by missing, differing or unavailable readback returns `pending_readback` and a nonzero exit status. Google documents that an insert may take up to 30 minutes to appear. Use this read-only command after a pending result or an uncertain connection failure. The original publication must still be current and pass the pilot.

```sh
bin/magento kramkit:feed:inventory 24 google_catalog 'KIT-27' Store17 \
  --verify --confirm-run "$RUN_ID"
```

Verification confirms the Merchant API inventory values for that product and location. Check Merchant Center for eligibility and serving. The CLI displays approved plan values and machine-readable results. Credentials, raw provider responses and artifact paths stay out of the output. [Local inventory readback](https://developers.google.com/merchant/api/reference/rest/inventories_v1/accounts.products.localInventories/list) · [Regional inventory readback](https://developers.google.com/merchant/api/reference/rest/inventories_v1/accounts.products.regionalInventories/list)
