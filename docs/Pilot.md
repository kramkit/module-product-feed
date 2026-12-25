# Published feed pilot

Run the pilot against one saved profile after its feed has been published. Use the profile for the real enabled store view you intend to pilot.

```bash
bin/magento kramkit:feed:pilot 12
```

The command checks the store view and matches the profile’s current revision, channel, and format to its selected publication. With manual review enabled, the publication must have an approval record. The full catalog scan must be no more than 24 hours old, including for a publication created by stock refresh.

The command checks the recorded audit guards, including offer count, minimum coverage, strict audit errors, change limits, and configured field coverage. It checks both published artifact hashes, independently validates the feed syntax and row count, and streams the canonical offer snapshot to verify its records, count, and checksum. It rereads the profile at the end to catch a concurrent change to the publication or revision.

Read `status` first. `ready` exits with code `0`. `blocked` exits with code `1` and gives the first blocker’s stable `code` and a corrective `next_step`. An invalid profile ID exits with code `2`. Check `counts` for the audit’s eligible and rejected offers, errors, and warnings when the report reaches the audit checks. The JSON omits profile and store names, internal identifiers, catalog records, paths, URLs, and credentials. It reports only local evidence and performs read-only checks.

For downstream checks, use [Storefront inspection](Storefront.md) and the [catalog delivery tools](Connections.md).
