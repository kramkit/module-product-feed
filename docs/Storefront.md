# Storefront parity inspection

Inspect the current publication for a profile from the Magento command line. The inspector verifies the feed and its offer snapshot and uses that publication's store view. The `--sku` option selects the exact product SKU. Omit `--sku` to inspect the first offer by default. Use `--limit` to inspect up to ten offers in publication order.

```sh
bin/magento kramkit:feed:inspect 12 --sku=TSHIRT-RED-S
bin/magento kramkit:feed:inspect 12 --sku=TSHIRT-RED-S --fetch
bin/magento kramkit:feed:inspect 12 --sku=TSHIRT-RED-S \
  --html=/tmp/guest-product.html --image=/tmp/published-image.jpg \
  --tracking-id=TSHIRT-RED-S
```

The first command reads the verified publication and store tracking configuration without fetching any storefront evidence. With `--fetch`, the inspector makes guest HTTPS requests to the published landing and image URLs. Landing pages must use the store's configured secure web or link host. Images may also use its configured secure media host. The inspector validates public DNS addresses, pins the HTTPS connection to a validated address, verifies TLS, and follows no redirects. Each transfer has a six-second deadline. DNS resolution uses the operating system resolver.

For local evidence, save the guest landing HTML and the exact published image to local regular files. The inspector accepts either file for a single SKU. Remote and local checks apply a 2 MiB HTML limit and an 8 MiB image limit. Public requests carry no customer session, cookies or authentication. The report includes HTTP status and content type for public evidence and raster dimensions when the image header is recognized.

The report compares the effective published price, currency and availability with Magento's static product markup and the matching schema.org JSON-LD Offer. It checks canonical page identity and robots directives. Canonical comparison ignores the query and fragment, allowing a configurable child offer to share its parent's canonical page.

For a variant, the inspector looks for the selected SKU in static HTML. Magento's configurable or swatch markup indicates possible client-side selection. Static Magento configuration can independently confirm the child by SKU or exact offer URL options and expose its configured final price. A ProductGroup can also provide an exact structured child offer. The selection and visible guest checks need guest HTML that exposes the selected SKU. For client-rendered themes, save the guest DOM after selecting the variant. The inspector does not execute scripts or evaluate CSS.

If KramKit Google Analytics is installed, its store-scoped SKU/entity-ID and parent/child settings provide the configured ID comparison. Supply `--tracking-id` with the item ID from an observed guest event, especially if a different integration emits your analytics.

The JSON report gives a status for each check. Exit code 0 means that all checks passed. Code 1 signals an input or publication error. Code 2 means a check found a mismatch. Code 3 means that evidence is incomplete.
