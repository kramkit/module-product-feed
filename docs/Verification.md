# Verification · 2.6.0

## Version 2.6 verification

Tested on Magento Open Source 2.4.9 in developer mode with PHP 8.4.18. The local installation was upgraded from 2.5 by applying the scoped declarative changes for the two suggestion tables and their indexes. A repeat comparison returned no pending feed schema changes. All 41 Composer requirements were satisfied. Magento resolved the new commands, REST service, cron jobs and Admin controllers. These checks cover one installed combination.

- PHPUnit 12.5.50 passed 252 tests with 12,470 assertions including the optional PyArrow round trip. Node passed 42 tests with no skips. Each advertised template and format pair retained its validated output and field order. Magento validated all 13 XML documents against their schemas.
- The installed integration suites completed 640 counted checks across attribution, marketplace updates, listing creation, delivery, channel files, publication, catalog auditing and operator controls. Additional tests covered authenticated snapshot paging, local suggestions and a transactional cart discount fixture. The promotion test exported the selected public rule to a private TSV and rejected the stale selection after deactivation. It removed the file and rolled back the rule.
- In the operator scenario, a worker stopped after a request at row 500. A second stop between processing and publication also preserved the earlier complete file. A test transport accepted the exact file only once. The review job scanned 115 offers in two batches. Two separate approvals retained both SKUs and a later unrelated profile revision blocked further approvals. The test removed the profile, suggestion rows and files.
- REST route checks used native Magento request processing, ACL fixtures, deserialization and response conversion. Additional calls combined a fixture role with the installed profile repository, Pilot and preview. External HTTPS routing and real integration tokens still need acceptance on the target installation.
- The Magento image cache generated a 484 × 600 primary image and two 484 × 600 gallery images. The original dimensions were 1,274 × 1,580 or 1,080 × 1,340. Magento rendered the progress and copy review controls with escaped values. The six email outcomes rendered as distinct plain-text messages without sending mail.
- A loopback explicit FTPS receiver confirmed binary upload, remote size verification, rename and cleanup after size mismatch. Tests rejected a wrong certificate name, an untrusted certificate, a missing TLS offer and an unprotected data channel. Google inventory used offline HTTP fixtures including readback and scope checks. External providers, SMTP and paid model requests were not exercised.

See [run controls and repeatable measurements](Performance.md) for the timed workloads. The prior release results below describe their original runs.

## Version 2.5 baseline

### Environment

Tested on Magento Open Source 2.4.9 in developer mode with PHP 8.4.18, Magento Inventory, PDO SQLite and three active store views. The two small views each exposed 21 products, including two configurable parents. Both reported missing data and rejected all 19 candidates. The larger view exposed 2,038 products. An offer can be present in more than one view.

The local upgrade from 2.4 added the listing journal using Magento's scoped declarative schema operations. A repeat schema comparison returned zero pending operations for this module. The local installation already had unrelated pending database changes. They were left untouched. The installed copy was refreshed and configuration and layout caches were cleaned. All 38 manifest requirements were satisfied locally. PHPStan level 4 passed for the runtime classes with the required Magento-generated factories.

### Results

- PHPUnit 12.5.50 passed 196 tests with 10,878 assertions. The suite exercised 520 template and format combinations across 402 templates. It removed each required field separately and checked corrupt output, service-specific conditions, namespaced shipping, promotion timestamps, case-insensitive IDs and XML field names. Node passed 32 editor, listing and storefront tests, including consent, withdrawal, prerendering and cross-origin suppression.
- The installed library harness passed 257 checks. A real EUR-store publication included the nested Dutch delivery charge. Changing its currency to USD blocked replacement and preserved the approved file. Each of the 215 direct destinations had a primary profile that validated in the installed Magento instance and appeared in a single-SKU comparison. A separate set of synthetic offers produced one verified default file per destination. A missing required value produced a blocking issue in each case. XML, delimited and JSON Lines examples were independently parsed after serialization.
- Magento rendered the seller template in both read-only and write-enabled modes, including an escaped SKU. The 2.5 standalone explorer ran in a local JavaScript test with a simulated document. Counts matched the module and all five listing drafts set manual approval, in-stock selection and the salable quantity limit.
- Earlier direct-file UI checks in version 2.3 used an isolated rendering of the Magento editor with the comparison response for one real catalog child. Both the editor and standalone explorer showed 215 grouped destinations and 133 shopping, advertising, affiliate and social commerce channels. The Admin comparison filter returned 70 price comparison services. AppLovin showed one passing offer and applied CSV to the draft. The offline Cheapita profile used a manual schedule, strict checks and approval.
- The installed catalog harness passed 134 checks, including strict restart, damaged files, rollback, token rotation and store isolation. The publication guard blocked removal of 1,890 offers even when all surviving rows passed validation.
- The publication harness passed 50 checks, including approval and decline, superseded candidates, field thresholds, alternate formats, campaign attribution and refresh. The remote harness passed 70 checks with the real Magento connection and item tables and a simulated Google transport. Test publications and remote state were removed.
- The attribution fixture passed 19 checks. It used the installed order observer registration, the observer with fixture credentials and cookies, and a Magento order saved inside a rolled-back transaction. Five ordered units less one cancellation and one refund yielded three units, 54 USD in revenue, 21 USD in cost, 33 USD gross profit and 4.5 ROAS on 12 USD of example spend. No customer checkout or payment was submitted.
- The marketplace and repair fixture passed 36 checks with a real Magento child and a simulated eBay transport. They covered approval, a read-only pilot, the website salable limit, simulated depletion before submission, independent readback, drift, damaged files, signed variant links and GTIN correction. The Google fixture verified a single approved price repair, rejection of repeat or unapproved repairs, and separate handling of unknown review status. The remaining seller transports and Meta Ads reports used mock HTTP tests.
- The installed listing fixture passed 40 checks. A real EUR child SKU produced an eBay command. The fixture rejected stale catalog data, a missing SKU, missing variant mappings, stale approvals, a mismatched seller, duplicate creation and a damaged snapshot. A simulated seller required a second step and independent confirmation before its offer ID was available to a separate update profile. A lost response and a crash before receipt storage remained unconfirmed. Scheduled readback stopped when the next seller action required approval. All five seller transports were exercised with simulated responses.
- The optional PyArrow round trip checked 2,050 rows in two groups, an independent read, Unicode, null and empty values, leading zeros, damaged input and overwrite protection. Set `KRAMKIT_TEST_PARQUET_PYTHON` to the test environment's PyArrow interpreter to include this check. OpenAI request and response handling used local test doubles.
- Evidence for the direct directory is receiver documentation, merchant onboarding instructions and local file checks. Some sites restrict automated access to their guides. A source link does not imply third-party certification. No live recipient import or paid provider call was performed.

### Measured catalog runs

One local run per channel and format. Times include catalog reading, checkpoints, validation, report and feed writing, file verification and publication. They exclude CLI bootstrap, external delivery and independent test parsing. Production performance depends on storage, index health and catalog shape.

| Channel | Format | Time (ms) | Feed bytes | Offers | Variants | Warnings |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Google | XML | 852.2 | 2128906 | 1891 | 1847 | 1921 |
| Google | CSV | 794.3 | 1339970 | 1891 | 1847 | 1921 |
| Meta | XML | 999.3 | 2128906 | 1891 | 1847 | 30 |
| Meta | CSV | 760.8 | 1339970 | 1891 | 1847 | 30 |

The reader evaluated 147 configurable parents separately. All 1,891 eligible offers were in stock. Before mapping a custom color attribute, 1,847 variants reported an unmapped option. Putting that attribute first removed all 1,847 findings. The test catalog still lacked manufacturer identifiers on 1,891 Google offers. Thirty gender labels needed normalization. The measured profiles supplied an example brand. They were never submitted to a channel.

### XML writer timing

In the 2.4 benchmark, the Google RSS writer produced 10,000 prepared rows with 13 columns and 122,500 populated values. Six timed trials after warm-up took 0.259027, 0.264402, 0.257699, 0.240752, 0.278138 and 0.309324 seconds. Median elapsed time fell from 0.338226 to 0.261712 seconds after reusing fixed field and output rules. The 7,545,017-byte file was identical before and after optimization. Independent parsing checked the field values, order and namespace after each run. These timings exclude catalog reads, mapping, independent verification and network transfer.

### Synthetic scale test

In the 2.4 benchmark, one million generated child records went through disk extraction, duplicate checking, analysis, XML writing, canonical snapshot writing and final XML verification in 193.47 seconds. A reader interruption after row 1,233 resumed from the committed cursor at 1,000. Exactly 1,000,000 offers were verified. The XML occupied 538,666,952 bytes, the offer snapshot 313,666,697 bytes and the checkpoint 513,298,432 bytes. PHP reported an 8,388,608-byte allocator peak with a 128 MiB memory limit. This excludes native SQLite memory, process overhead and filesystem caches.

The generated-data test omits Magento catalog queries, previous-snapshot comparison, channel network latency, remote ledger staging and storefront requests. The result does not establish end-to-end throughput for a million-product Magento store.

## Repeat

Run from a disposable Magento root with the module installed, fresh generated classes and no external connection or webhook subscriptions. Substitute the store ID, child color attribute and exact unique child SKU. The optional third argument must select one offer in a catalog with multiple eligible offers. Use a store with EUR prices for the additional nested shipping and currency checks. The listing fixture needs a configurable child and an HTTPS media base URL. The marketplace fixture expects a managed EUR SKU with at least three salable units and a unique SKU prefix. The attribution fixture requires one database connection for sales and feed records. The publication harness expects one child with size and color and another enabled SKU with additional gallery images. Use a secure store base URL and writable local storage. The integration scripts remove their temporary profiles, ledger rows and artifacts. The promotions fixture takes a store code, writes a temporary public rule inside a rolled-back transaction and checks private file cleanup. The operator workflow needs at least 500 scanned products, 115 eligible offers and four title recommendations in the first 115. Reserve several gigabytes of temporary storage for the scale test.

```sh
php vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php app/code/KramKit/ProductFeed/Test/Unit
node --test app/code/KramKit/ProductFeed/Test/Frontend/*.cjs
php app/code/KramKit/ProductFeed/Test/Integration/verify.php 1 color SHIRT-BLUE-S
php app/code/KramKit/ProductFeed/Test/Integration/api.php
php app/code/KramKit/ProductFeed/Test/Integration/optimization.php .
php app/code/KramKit/ProductFeed/Test/Integration/promotions.php default
php app/code/KramKit/ProductFeed/Test/Integration/control.php 1 color
php app/code/KramKit/ProductFeed/Test/Integration/remote.php 1
php app/code/KramKit/ProductFeed/Test/Integration/marketplace.php 1 SHIRT-BLUE-S
php app/code/KramKit/ProductFeed/Test/Integration/listing.php 1 SHIRT-BLUE-S
php app/code/KramKit/ProductFeed/Test/Integration/attribution.php 1
php app/code/KramKit/ProductFeed/Test/Integration/publication.php 1 SHIRT-BLUE-S color SHIRT-GREEN-S
php app/code/KramKit/ProductFeed/Test/Integration/library.php 1 SHIRT-BLUE-S color
php -d memory_limit=128M app/code/KramKit/ProductFeed/Test/Performance/stream.php 1000000
```

## External acceptance status

The local test environment has no configured seller connections or approved live store. No authenticated trial has been performed. To resume, provision an authorized store view with a known assortment and isolated test accounts for Google Merchant, Meta Catalog, Meta Ads, Amazon, eBay, Walmart, Allegro and Kaufland. Confirm the seller identity, category requirements, test SKU reservations and authorization for any fees. For copy drafting, supply an authorized model and key and approve the selected fact sample. Give the CLI access to the named secret environment variables. Keep writes off until the planned SKU and target are confirmed. Record the account review outcome, remote item price, inventory, click and order reconciliation, report spend and timing in the merchant’s private records. A comparable full-feed benchmark requires access to both installations, identical data, hardware, field sets, indexing state and validation settings.

## Remaining acceptance

Test the intended Magento and PHP matrix, full production-mode compilation, authenticated Admin workflow, real customer tax contexts, any custom product types and shared storage on staging. Validate network delivery with designated Google and Meta test accounts, production-like HTTPS, SFTP and S3 endpoints, and any enabled webhook subscriptions. Run the public HTTPS storefront inspection on the configured production-like host and review JavaScript-dependent checks in a browser. No marketplace acceptance, delivery latency guarantee or live deployment is claimed.

## Connected account acceptance

No second licensed feed engine was available for the measurements in the installed modules or Composer dependencies. A matched external timing requires an authorized installation and equivalent output settings on the same catalog.

The test installation reported `not_configured` for remote delivery and external ranking in [local diagnostics](Diagnostics.md). No Google or Meta test catalogs or OpenAI credentials were configured. Live acceptance requires designated isolated accounts and deployment credentials available to the CLI. First verify read access on both catalogs, and authorize and run the synthetic OpenAI probe separately. Only after confirming the isolated destinations and write scope should the delivery trial proceed. To verify remote delivery, configure isolated test destinations and a restricted test assortment. Review the source, account, labels, language, currency and IDs before enabling each connection. Use the [connection guide](Connections.md) for the commands.

1. Stage a baseline, capture the accepted count and reconcile a known variant with the platform. Verify its actual diagnostics and approval state.
2. Change the price and availability on staging. Measure from the indexed change through generation and acknowledgment. Check that unchanged items stay out of the update batch.
3. Trigger a controlled rejection with the destination’s test facilities, review the item status and confirm a corrected retry. Check a rollback hold and confirm removed SKUs remain untouched.
4. For file destinations, download the received test object independently and compare its SHA-256 with the accepted feed. Check FTPS certificate and transfer mode requirements, SFTP key pinning, HTTPS authentication and bucket access separately.
5. Repeat on production-like hardware with real catalog distributions and concurrent background work. Record time to first publication, time to recover, rejected item share, queue lag and peak disk use before setting customer-facing targets.
