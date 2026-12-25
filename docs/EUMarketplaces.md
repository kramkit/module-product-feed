# Allegro and Kaufland price and stock connections

Use the **Allegro · Price and stock API** (`allegro_sync`) or **Kaufland · Price and stock API** (`kaufland_sync`) profile for offers already present in the seller account. Publish an accepted snapshot with the canonical fields `id`, `price`, `sale_price`, `quantity`, `availability`, and `marketplace_id`. Map `marketplace_id` from a product attribute containing the actual offer ID or unit ID for each SKU. The identifier is specific to the seller and destination. Set the profile currency to match the destination and use the exact Magento SKU as the marketplace's seller reference. Prices use the active sale price when present. Quantities are absolute, whole numbers. An out-of-stock row must have a quantity of zero.

Keep `allow_writes` and `automatic` set to `false` while reviewing the plan. Put the following entries inside the `kramkit_feed_remote` array in `app/etc/env.php`. Assign the actual profile IDs and supply the named credentials in the CLI and Magento cron process environments.

## Allegro

```php
'allegro-pl-test' => [
    'enabled' => true,
    'allow_writes' => false,
    'automatic' => false,
    'profile_id' => 14,
    'type' => 'allegro',
    'account' => '12345678',
    'environment' => 'sandbox',
    'marketplace' => 'allegro-pl',
    'token_env' => 'PRODUCT_FEED_ALLEGRO_SANDBOX_ACCESS_TOKEN',
],
```

Use `sandbox` for the Allegro Sandbox and `production` for live offers. Set `account` to the numeric seller ID returned by `GET /me`. Use a seller-authorized OAuth access token with `allegro:api:profile:read`, `allegro:api:sale:offers:read`, and `allegro:api:sale:offers:write`. Refresh the access token with your credential manager and make the current value available to each CLI and cron process. Use the seller account, app registration, token, and offer IDs for the same environment.

The connection writes the base market price and the offer's shared stock for Buy Now offers counted in units. Use `allegro-pl` with PLN, `allegro-cz` with CZK, `allegro-sk` with EUR, or `allegro-hu` with HUF. HUF amounts must be whole and end in 0 or 5. The optional `currency` setting must match the selected market. In the profile use Allegro’s numeric offer `id` for `marketplace_id`. The offer's `external.id` must equal the Magento SKU. One Fulfillment manages stock in Allegro’s warehouse and lies outside this connector’s stock update scope. Additional markets can share the stock and apply their own price rules.

The connector checks the seller account and reads the mapped offer before sending `sellingMode.price` and `stock.available`. Allegro can process the patch asynchronously. The connection keeps the operation ID and waits for the operation endpoint to report completion before checking the updated offer. A pending operation has yet to establish the applied values. A zero quantity can end the listing under Allegro’s own rules. Manage publication or reactivation in Allegro when needed.

- [Allegro REST API reference](https://developer.allegro.pl/documentation)
- [Allegro OAuth authorization and scopes](https://developer.allegro.pl/tutorials/uwierzytelnianie-i-autoryzacja-zlq9e75GdIR)
- [Allegro production and Sandbox endpoints](https://developer.allegro.pl/tutorials/informacje-podstawowe-b21569boAI1)
- [Allegro offer editing and asynchronous status](https://developer.allegro.pl/tutorials/jak-zarzadzac-ofertami-7GzB2L37ase)
- [Allegro base and additional marketplaces](https://developer.allegro.pl/tutorials/wystawianie-i-zarzadzanie-oferta-w-serwisach-zagranicznych-wwzjP4M8gTZ)

## Kaufland

```php
'kaufland-de-test' => [
    'enabled' => true,
    'allow_writes' => false,
    'automatic' => false,
    'profile_id' => 15,
    'type' => 'kaufland',
    'account' => 'seller-example',
    'environment' => 'playground',
    'storefront' => 'de',
    'client_key_env' => 'PRODUCT_FEED_KAUFLAND_CLIENT_KEY',
    'secret_key_env' => 'PRODUCT_FEED_KAUFLAND_SECRET_KEY',
],
```

Use `playground` for the Seller API Playground or `production` for live inventory. Kaufland activates Playground access for the seller account and uses the Client Key and Secret Key issued for that account. The `account` setting is a stable local identifier for the seller. The signed request accesses that seller's units. Technology Partner credentials can be provided with both `partner_client_key_env` and `partner_secret_key_env`. Keep the Magento host clock synchronized for the signed requests.

Use the storefront code configured in the seller account. `cz` uses CZK, `pl` uses PLN, and `de`, `sk`, `at`, `fr`, `it`, `es`, and `nl` use EUR. The optional `currency` setting must match the storefront. In the profile map `marketplace_id` to Kaufland’s numeric `id_unit`. The unit’s seller reference `id_offer` must equal the Magento SKU. Use units fulfilled by the merchant. The connection checks the exact unit, SKU, storefront, currency, and fulfillment mode before updating it.

The connector patches `listing_price` in minor currency units and `amount` as absolute stock. It reconciles the stored listing price, customer-facing price, and quantity through a separate unit read. Kaufland Smart Pricing or a concurrent edit can lead to a different customer price. A readback discrepancy remains unconfirmed until the intended values can be observed. Maintain price automation and listing status in the Seller Portal.

- [Kaufland inventory and single-unit updates](https://sellerapi.kaufland.com/?page=inventory)
- [Kaufland Seller API request signing and authentication](https://sellerapi.kaufland.com/?page=rest-api)
- [Kaufland Seller API OpenAPI specification](https://sellerapi.kaufland.com/swagger.json)
- [Kaufland Seller API Playground](https://sellerapi.kaufland.com/?page=playground)

## Verify a SKU

```bash
bin/magento kramkit:feed:remote plan 14 allegro-pl-test --sku='COAT-1042'
bin/magento kramkit:feed:remote plan 15 kaufland-de-test --sku='COAT-1042'
```

Confirm that the plan identifies the intended SKU, offer, currency, price, and quantity. A plan reads the accepted snapshot locally. Enable `allow_writes` when ready to send the tested change.

```bash
bin/magento kramkit:feed:remote sync 14 allegro-pl-test --sku='COAT-1042'
bin/magento kramkit:feed:remote reconcile 14 allegro-pl-test --sku='COAT-1042'
bin/magento kramkit:feed:remote sync 15 kaufland-de-test --sku='COAT-1042'
bin/magento kramkit:feed:remote reconcile 15 kaufland-de-test --sku='COAT-1042'
```

Verify that reconciliation reports `matches` with the intended price and quantity. Remote validation can fail for a stale mapping, an expired credential, or a destination-specific price or inventory restriction. Review the returned error code and the mapped offer in the appropriate seller portal. Retry after correcting the cause. Enable `automatic` to let cron deliver future accepted changes.

These connections maintain existing offer price and stock. Use the [creation profiles](EUListings.md) for new listings and activation. Manage removal, orders, promotional pricing and shipping in the seller portal. Use separate profiles and connection names for test and production. See [Catalog connections and file delivery](Connections.md) for publication and retry behavior.
