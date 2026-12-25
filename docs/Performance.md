# Export progress and performance

## Monitor and stop an active run

Open the saved profile during generation. Its progress card polls every four seconds until the selected run finishes, the session expires or the connection fails. During catalog extraction the final count may be unknown. Processing and file verification show the number of products or offers checked in that phase. Open the profile again to view the final history.

Use **Stop this run** with the confirmation box and the view, manage and run permissions. From the Magento root, replace 12 with the profile ID and 345 with the exact active run ID returned by the first command.

```sh
php bin/magento kramkit:feed progress 12
php bin/magento kramkit:feed stop 12 --target=345
php bin/magento kramkit:feed history 12
```

Stop is cooperative. A database flag is checked at phase changes, every 500 input rows, during output validation and before the final publication transaction. A slow query, storage operation or interrupted worker can delay completion. The worker removes partial output and records a stopped run. The previously published file and fetch URL stay available. If the publication committed first, the stop request is refused. A stale run number cannot stop a newer export. Stopping a run leaves the regular schedule and external account state unchanged. [REST clients](Api.md) can monitor and stop runs as well.

## Local measurements

The comparison used Magento Open Source 2.4.9 in developer mode, PHP 8.4.18, the same store view and indexed data, and the same machine and PHP limits. Each version loaded its own module code in a fresh PHP process for each suite. Both versions ran the same test harness. The table reports wall-clock time. The reduction is the difference divided by the earlier time.

| Workload | 2.5.0 | 2.6.0 | Time saved | Runs per version |
| --- | ---: | ---: | ---: | ---: |
| Google XML | 793.86 ms | 694.27 ms | 12.5% | 8 |
| Google CSV | 717.29 ms | 639.17 ms | 10.9% | 8 |
| Meta XML | 749.83 ms | 680.57 ms | 9.2% | 8 |
| Meta CSV | 714.35 ms | 617.16 ms | 13.6% | 8 |
| Google custom pipe-delimited file | 699.33 ms | 610.43 ms | 12.7% | 8 |
| Synthetic Meta XML, 50,000 offers | 6.586 s | 4.110 s | 37.6% | 4 |
| Synthetic Meta XML, 1,000,000 offers | 137.257 s | 88.029 s | 35.9% | 1 |

For the repeated tests, A was 2.5.0 and B was 2.6.0. The order was A B B A B A A B, reversing the catalog cases on passes 3, 4, 7 and 8. We repeated this sequence for the installed catalog after adding the optional image size control with the original images still selected. Each catalog entry uses the median of eight trials per version. The 50,000-row test uses four trials per version. The million-row pair ran once in A B order. No confidence interval or production service level is implied. Disk caches were left intact.

**Installed catalog.** Each case created an isolated profile and generated its first publication outside the timer. The measured second generation included reading 2,038 store products, resolving 147 configurable parents, auditing and exporting 1,891 offers including 1,847 variants, comparing the previous publication, verifying output and switching the published run. All five cases recorded zero errors. Both standard Google cases reported 1,921 warnings, custom Google reported 1,891 and both Meta cases reported 30 each. Every feed, canonical snapshot and audit report matched its corresponding SHA-256 digest across both versions and all repetitions. Median PHP allocator peaks were unchanged for each case and ranged from 55.5 to 59.52 MiB. Bootstrap, profile creation, test assertions and cleanup were outside the timed section. No delivery ran.

**Synthetic stream.** The generator intentionally interrupted extraction and resumed at committed row 1,000. The timer includes extraction to SQLite, duplicate checks, mapping, validation, XML and snapshot writing and final XML verification. The million-row XML comprised 538,666,952 bytes and the snapshot 313,666,697 bytes. At both sizes the two output digests matched across releases. The PHP allocator peak was 8 MiB with a 128 MiB limit. This excludes native SQLite allocations, filesystem cache and process overhead. No Magento product query, previous publication, provider request or endpoint throughput is simulated here.

## Repeat on staging

Start with an isolated copy without webhooks, scheduled jobs or remote credentials. Install the release under test with current generated classes, valid indexes and a matching catalog snapshot. Keep the same harness for both builds. Use the store ID and child color attribute of your fixture in place of the examples. Allow several gigabytes of free space in the temporary directory. Save the JSON lines from each run and compare counts and SHA-256 values before interpreting elapsed time.

```sh
php -d memory_limit=768M app/code/KramKit/ProductFeed/Test/Performance/catalog.php 3 'color|catalog_color'
php -d memory_limit=768M app/code/KramKit/ProductFeed/Test/Performance/catalog.php 3 'color|catalog_color' reverse
php -d memory_limit=128M app/code/KramKit/ProductFeed/Test/Performance/stream.php 50000
php -d memory_limit=128M app/code/KramKit/ProductFeed/Test/Performance/stream.php 1000000
```

For cross-product measurements, use separately licensed staging installations on the same hardware. Match store, catalog, variant choice, stock filters, mapped columns, pricing, format, compression, validation, indexing and warm-up. Verify SKU sets and normalized values. Report file generation and independent validation separately when the products perform different work. These figures cover only the two KramKit releases.
