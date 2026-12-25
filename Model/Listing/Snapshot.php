<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Runner;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Failure;

class Snapshot
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $files,
        private readonly Pilot $pilot,
        private readonly Runner $runner
    ) {
    }

    /** Re-evaluate the exact Magento item before each remote mutation, including delayed activations. */
    public function assertCurrent(array $profile, array $approved): void
    {
        $definition = $profile['definition'];
        $preview = $this->runner->preview($definition, $approved['id']);
        $item = $preview['samples'][0] ?? [];
        if (count($preview['samples']) !== 1 || ($item['status'] ?? '') !== 'eligible'
            || $item['sku'] !== $approved['id']) {
            throw new Failure('listing_no_longer_eligible');
        }
        $channel = $definition['channel'];
        $current = array_intersect_key(Fields::forOutput($item['row'], $channel),
            Layout::resolve($channel, 'jsonl', '')['fields']);
        // Signed attribution links belong to the approved run and are absent from an unsaved preview.
        if (!empty($definition['attribution_enabled'])) {
            unset($current['link'], $approved['link']);
        }
        ksort($current);
        ksort($approved);
        if ($current !== $approved) {
            throw new Failure('listing_catalog_changed');
        }
    }

    /** The caller holds the profile lock through the final stock check and command. */
    public function read(array $profile, string $type, array $skus): array
    {
        $d = $profile['definition'];
        if ($d['channel'] !== $type . '_listing' || $d['format'] !== 'jsonl' || empty($d['review_required'])
            || empty($d['limit_to_salable']) || empty($d['strict'])) {
            throw new Failure('listing_profile_required');
        }
        $pilot = $this->pilot->run((int)$profile['id']);
        if ($pilot['status'] !== 'ready') {
            throw new Failure($pilot['blockers'][0]['code'] ?? 'listing_publication_unavailable');
        }
        $run = $this->profiles->run((int)$profile['published_id']);
        $snapshot = $this->files->path((int)$run['id'], 'offers.jsonl');
        $stream = @fopen($snapshot, 'rb');
        if (!$stream) {
            throw new Failure('listing_snapshot_unavailable');
        }
        $wanted = array_fill_keys($skus, true);
        $selected = [];
        try {
            $digest = hash_init('sha256');
            while (($line = fgets($stream, 4194305)) !== false) {
                hash_update($digest, $line);
                $row = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
                if (!is_string($row['id'] ?? null) || !str_ends_with($line, "\n")) {
                    throw new Failure('invalid_listing_snapshot');
                }
                $sku = $row['id'];
                if (!isset($wanted[$sku])) {
                    continue;
                }
                if (isset($selected[$sku])) {
                    throw new Failure('duplicate_listing_sku');
                }
                if ($row['availability'] !== 'in_stock' || (int)$row['quantity'] <= 0) {
                    throw new Failure('listing_unavailable');
                }
                $selected[$sku] = $row;
            }
            if (!feof($stream) || !hash_equals($run['summary']['offers_hash'], hash_final($digest))) {
                throw new Failure('listing_snapshot_damaged');
            }
        } finally {
            fclose($stream);
        }
        if (count($selected) !== count($skus)) {
            throw new Failure('listing_sku_not_published');
        }
        return $selected;
    }
}
