# Background copy optimization

Optimization creates reviewable title and description suggestions using the canonical offer snapshot of a current publication. Suggestions and decisions are stored in the optimization job. Approved copy takes effect after the next feed publication.

## Start a local job

Publish the profile and check it with `bin/magento kramkit:feed:pilot 42`. The pilot must report `ready`. Then enqueue a job and use the returned job ID for subsequent commands.

```sh
bin/magento kramkit:feed:optimize enqueue 42 --mode local-title
bin/magento kramkit:feed:optimize status 17
bin/magento kramkit:feed:optimize work 17
```

- `local-title` suggests a title using the published title and distinct brand, color, size or material facts from the same offer. The channel's field limits still apply.
- `local-description` removes repetitive sentences only when every distinct sentence is safe to retain in its original order. Descriptions that have no supported improvement are skipped.
- Both modes are free of external API fees and work without model credentials.

An enqueue request for the same profile, revision, publication and mode returns the original job. The optional `--max-offers` limits scanning to the first offers in publication order and is fixed when the job is created. Each worker call handles up to 100 offers locally or four with OpenAI, subject to an additional byte limit. A content seal of the Pilot-verified snapshot lets a worker resume at its saved offset and authenticate the bytes it reads. Queueing and reviewing run full Pilot checks, so those operations take time on large publications.

## Enable the scheduled worker

Run Magento cron as usual and explicitly set `KRAMKIT_FEED_OPTIMIZATION_CRON=1` in its worker environment. The module checks the queue every minute after this opt-in. A single invocation processes up to five local pages or one OpenAI page. CLI work remains available without the cron setting. No job starts until an operator explicitly enqueues it.

The full publication must remain current, intact and within the Pilot's 24-hour freshness window. Plan work and review before the scheduled publication changes. For large feeds, use an offer limit or run additional bounded `work` calls. A job becomes stale when its source no longer qualifies. Generate a fresh publication and create a new job if that happens.

## Optional OpenAI optimization

Use dedicated `KRAMKIT_FEED_OPENAI_KEY` and `KRAMKIT_FEED_OPENAI_MODEL` environment settings as described in [Product copy drafts](Copy.md). Set `KRAMKIT_FEED_OPTIMIZATION_OPENAI=1` for the operator and any worker allowed to process OpenAI jobs. Enqueue each job with explicit consent and an offer limit from 1 to 1,000.

```sh
bin/magento kramkit:feed:optimize enqueue 42 --mode openai --max-offers 50 --send-to-openai
```

OpenAI receives filtered published title facts and description sentences, indexed within a batch. The model chooses permitted fields and sentence indexes. Magento validates the selections and assembles drafts locally. Provider charges may apply. A failed or interrupted batch stops until an operator authorizes a retry, which can repeat a charge for a prior request whose outcome is unknown.

```sh
bin/magento kramkit:feed:optimize retry 17 --send-to-openai
```

## Review and apply copy

Open the profile's Optimization panel in Magento Admin. Operators with both profile management and publication permissions can queue local optimization and review the last ten jobs, including OpenAI jobs queued through the CLI. Each page shows up to 20 suggestions. Select pending SKUs to approve or reject them. You can continue reviewing the next page while the source publication remains current and changes to the profile come only from approvals in the same job.

Wait for the job to reach `ready`. Export a new private CSV for review. It contains the exact SKU, decision state, prior title and description, and proposed values. A blank proposed value means the job has no change for that field. The displayed prior text is limited to 512 title characters and 5,000 description characters.

```sh
bin/magento kramkit:feed:optimize export 17 --file /private/review/job-17.csv
bin/magento kramkit:feed:optimize reject 17 --sku 'SAMPLE-01'
bin/magento kramkit:feed:optimize approve 17 --sku 'SAMPLE-02' --sku 'SAMPLE-03'
```

Review up to 500 exact pending SKUs in each command. Approval verifies both the source publication and the profile revision. It saves the selected fields in a new profile revision, using an exact-SKU overlay that retains existing supplemental data and previously approved fields. The job tracks its own approval revisions so other pending suggestions can still be reviewed. Publishing a fresh feed or saving unrelated profile changes invalidates the job for further decisions. Restore an earlier profile revision to undo the corresponding approvals. Generate and verify a new feed to publish the new copy through the usual publication workflow.

`status` reports the source revision, publication, processing state, scanned offers, target offers and suggestion counts. `processing` on an idle OpenAI job means a worker was interrupted during a potentially billable batch. Inspect `failed` and `stale` jobs using `status` and `export`. Deleting a profile removes its optimization jobs and decisions. Keep exported CSVs in a private review location.
