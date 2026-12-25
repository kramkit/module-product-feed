# Export a published feed to Apache Parquet

The optional CLI export writes the current profile’s canonical offer snapshot to a private Apache Parquet file for analytics and reporting. The profile still generates its configured XML, CSV, TSV, JSON, or JSON Lines feed. The export uses the same publication checks as `kramkit:feed:pilot`. Generate and publish a fresh full feed for the current profile revision first. Approve the candidate when the profile requires manual review.

## Configure the optional runtime

Create a Python virtual environment outside the web root, install PyArrow in it, and make the interpreter executable by the Magento CLI user. Choose a PyArrow release that supports the server’s Python version. The exporter uses the Parquet support provided by PyArrow. [Apache Arrow Parquet documentation](https://arrow.apache.org/docs/python/parquet/parquet.html)

Add the interpreter’s absolute path to Magento’s `app/etc/env.php` deployment configuration.

```php
'kramkit_feed_parquet_python' => '/opt/kramkit-parquet/bin/python',
```

Run the export as the Magento filesystem user with PHP process execution enabled. The interpreter runs locally and reads the approved snapshot through an inherited file descriptor.

## Export a profile

```bash
bin/magento kramkit:feed:parquet 42
bin/magento kramkit:feed:parquet 42 --name=catalog-analytics.parquet
```

The default file name is `<profile-id>-<publication-id>.parquet`. An explicit name must be a file name ending in `.parquet` and may use ASCII letters, digits, dots, hyphens and underscores. Magento writes it under `var/kramkit_product_feed/exports/` with file permissions `0600`. The command reports the publication ID, row count, row group count, and source SHA-256 checksum after verifying the export. An existing name is reserved for its original file. To run another export, choose a new file name.

The export uses the names of the canonical fields selected by the published layout. Format-specific labels, spreadsheet escaping, and the internal Magento entity identifier are omitted. Every column is a UTF-8 string, so values such as SKU `00042` and price `12.30 EUR` retain their original text. A missing field becomes null and an explicit empty value remains an empty string. Each file embeds the Magento profile ID, publication ID, and source checksum in its schema metadata.

If the pilot fails, use its reported blocker to correct the publication. `parquet_runtime_unavailable` means the configured interpreter or its PyArrow dependency is unavailable. `offer_snapshot_integrity_failed` means the canonical offer snapshot failed validation or its bytes disagreed with the approved checksum. `parquet_conversion_failed` or `parquet_verification_failed` means no final export was published. Existing exports remain in the private directory until the filesystem owner removes them under the site’s retention policy.
