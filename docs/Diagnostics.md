# Check integration readiness

With publication permissions, open **Integration readiness** beside the Magento profile list to see local checks for the web process. The panel never contacts an external service. The web process can have a different environment from the scheduled worker. Keep credentials scoped to the processes that need them.

Run the doctor from the Magento CLI using the environment intended for scheduled delivery or title ranking.

```sh
bin/magento kramkit:feed:doctor
bin/magento kramkit:feed:doctor --connection=merchant-us
```

The JSON report lists enabled deployment connections in configuration order and identifies each by its delivery type and Magento profile ID. It checks the configuration, availability of explicitly configured credentials, required libraries and, for SFTP, local private key file permissions. It also shows the active title ranking provider and any missing setup. Connection names, destination addresses, remote account identifiers, credential values and private file locations are omitted. The command reads no product or customer records and performs no feed, catalog, configuration or ledger writes.

By default all checks are local. A `configured` entry means its local prerequisites passed. Google Application Default Credentials and the AWS credential chain are identified without resolving them. Destination access, remote permissions and the state of a Magento profile or publication require separate verification. An optional integration with no configuration is reported as `not_configured`.

## Check Google or Meta catalog read access

Supply one enabled connection name. Use the name from deployment configuration, as in [Connections and catalog delivery](Connections.md).

```sh
bin/magento kramkit:feed:doctor --connection=merchant-us --check-remote
bin/magento kramkit:feed:doctor --connection=meta-us --check-remote
```

- **Google** requests the configured Merchant Center data source. The check verifies the returned resource, an API product data source, and any language and feed label restrictions. Google can require an OAuth token exchange through the connection's configured credentials. [Google Merchant API data source lookup](https://developers.google.com/merchant/api/reference/rest/datasources_v1/accounts.dataSources/get)
- **Meta** requests the configured catalog's ID and product count to confirm access to a catalog node. It uses the connection's configured Graph API version. [Meta Business SDK Product Catalog resource](https://github.com/meta/facebook-python-business-sdk/blob/main/facebook_business/adobjects/productcatalog.py)
- **HTTPS, SFTP and S3** are checked locally. Verify access for actual deliveries through the receiving system and the delivery workflow described in [Connections and catalog delivery](Connections.md).

`verified` confirms that the credential could read the selected resource at the time of the check. Confirm write permissions through your provider's access settings and verify delivery separately.

## Probe OpenAI title ranking

Run the probe after configuring the OpenAI provider, a dedicated key and a supported model as described in [Supplemental feed data and content suggestions](Enrichment.md).

```sh
bin/magento kramkit:feed:doctor --probe-openai
```

This opt-in sends one ranking request for a fixed synthetic title and color to the OpenAI Responses API. Charges may apply. The request uses `store=false` and the normal structured response validation. The result reports whether the provider returned usable ranked fact keys. No Magento catalog content or generated output is included in the report. The merchant ranking endpoint is checked locally. [OpenAI Structured Outputs](https://developers.openai.com/api/docs/guides/structured-outputs)

The command exits with `0` when the checks performed passed or the optional integrations are unconfigured. It exits with `1` for configuration issues, unsuccessful live checks or an execution error. Read each entry's `status`, `live.status` and any `next_step` to decide what to check next.
