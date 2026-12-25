# Feed management REST API

Use an HTTPS Magento REST endpoint such as `https://shop.example/rest/default/V1/kramkit/feed`. Replace `default` with the Magento store-view code in the request URL. Each profile selects its own catalog store view with `store_id`.

Use a Magento administrator access token or a Magento integration authorized for the required Catalog Inventory → Product Feeds and Catalog Audit resources. Use the authentication method enabled for that credential on the installation. All routes require the feed `view` resource. The table lists additional permissions under `KramKit_ProductFeed`.

| Method and path relative to `/V1/kramkit/feed` | Additional permission | Parameters |
| --- | --- | --- |
| `GET /profiles` | | Optional `page` and `page_size` |
| `GET /templates` | | Optional `page` and `page_size` |
| `GET /profiles/{id}` | `manage` | Profile ID |
| `POST /profiles` | `manage` | `definition_json` |
| `PUT /profiles/{id}` | `manage` | `revision`, `definition_json` |
| `POST /profiles/{id}/duplicate` | `manage` | Source `revision`, new `name` |
| `DELETE /profiles/{id}` | `delete` | Query `revision` and `confirmation=DELETE` |
| `POST /profiles/{id}/queue` | `run` | `revision`, `action` of `generate` or `audit` |
| `POST /profiles/{id}/stop` | `manage` and `run` | `revision`, `run_id` |
| `POST /profiles/{id}/preview` | `manage` | `revision`, optional exact `sku` |
| `GET /profiles/{id}/verification` | | Profile ID |
| `GET /profiles/{id}/status` | | Profile ID |
| `POST /profiles/{id}/delivery` | `manage` and `publish` | `revision`, current published `run_id`, configured `connection`, `confirmation` of `DELIVER` |

List responses contain `items`, `page`, `page_size`, and `total_count`. Page numbering accepts 1–1,000,000. Page size defaults to 20 and accepts 1–100 items. Profiles are sorted by descending ID and templates by ascending code. Use a returned template code as the definition's `channel` and its recommended `format` as the initial file format.

## Create and edit profiles

Set `Content-Type: application/json` when sending a body. `definition_json` is a string containing one JSON object with an optional `mapping` object. The string preserves the field names used by the profile builder and its [validation rules](Builder.md). Magento validates each submitted definition and limits the JSON string to 4 MiB.

```json
{
  "definition_json": "{\"name\":\"Winter Footwear\",\"store_id\":3,\"channel\":\"google\",\"format\":\"xml\",\"mapping\":{\"brand\":\"manufacturer\"}}"
}
```

Use an active store view and a catalog attribute available in the installation. Creation returns the new `profile_id`, `revision`, and `status`. Read `definition_json` from the profile endpoint, parse it, edit it, and serialize it again for a replacement with the current `revision`. Unspecified settings use the profile defaults. When the store view and channel match, an update retains existing supplemental and listing data if those fields are omitted. Set a field explicitly to an empty string to clear it. Profile reads omit the inline data. Apply approved copy through the [copy review workflow](Copy.md).

A role with `publish` permission can turn off manual publication review for an existing reviewed profile. Duplication creates a new profile from the source revision and resets schedules, fast refresh, post-import actions, and condition confirmation. Check the copy before enabling its schedule.

Delete uses the revision and confirmation from the query string. Deleting a profile removes its local feed and run history. It does not issue deletions to a destination.

```text
DELETE /rest/default/V1/kramkit/feed/profiles/4?revision=2&confirmation=DELETE
```

## Preview, run, and verify

A preview checks the first 50 catalog candidates or looks up one SKU. It returns coverage, issue counts and up to 12 results with product IDs, mapped field names, and issue codes. Use a full audit to check the entire configured selection. Use Magento Admin when you need sample field values or the serialized sample.

The queue action schedules work for Magento cron. For example, send `{"revision":2,"action":"generate"}` to `POST /profiles/4/queue`. Poll the status endpoint for the queued action, next schedule, active publication ID, latest run, and active progress. Use the current `run_id` from progress when requesting a stop. The worker applies the stop request at a processing checkpoint.

Verification runs the local [pilot checks](Pilot.md) on the active publication. A `ready` result verifies the current revision, required approval, freshness, audit results, file structure, and integrity. A `blocked` result includes diagnostic codes and the next required steps.

Operational responses use `profile_id`, `revision`, `status`, and, when applicable, a `details_json` string containing the report object. Read the latest profile or run status after a conflict response. Invalid input receives HTTP 400, missing profiles receive HTTP 404, and conflicts such as stale revisions and existing queued operations receive HTTP 409.

## Deliver a verified publication

Configure and authorize the connection in Magento deployment settings before requesting delivery. [Connection setup](Connections.md) explains destination configuration, automatic delivery and marketplace permissions. Use a named connection enabled for automatic delivery and assigned to the target profile. Send both the current revision and the exact published run ID.

```json
{
  "revision": 2,
  "run_id": 12,
  "connection": "catalog_feed",
  "confirmation": "DELIVER"
}
```

Delivery uses the existing connector and applies the local verification, publication revision, checksum and connection guards. A successful API response describes the native connection state and available counts. Check the staged or uploaded run ID and provider processing state before considering remote delivery complete. Credential configuration, fetch URL management, artifact downloads, and provider operation details are administered through their existing workflows.

## Verify the REST contract locally

Run the following from the module directory. For a checkout outside Magento, set `KRAMKIT_FEED_TEST_MAGENTO` to the Magento root. The harness uses Magento's route configuration, permission checks, request deserialization, service input processing and output serialization with in-memory feed fixtures.

```sh
php Test/Integration/api.php
```
