<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Exception\LocalizedException;

/** Join verified creations to their own seller's price and inventory snapshot. */
class References
{
    public function __construct(
        private readonly Connection $connections,
        private readonly Profiles $profiles,
        private readonly Journal $journal
    ) {
    }

    public function source(array $definition, int $profileId): ?array
    {
        $name = $definition['listing_source'] ?? '';
        if ($name === '') {
            return null;
        }
        $s = $this->connections->all()[$name] ?? [];
        if (empty($s['listing_profile_id']) || $s['listing_profile_id'] === $s['profile_id']
            || ($profileId && $s['profile_id'] !== $profileId) || $definition['channel'] !== $s['type'] . '_sync') {
            throw new LocalizedException(__('Assign distinct creation and price profiles to this seller connection.'));
        }
        $listing = $this->profiles->get($s['listing_profile_id'])['definition'];
        if ($listing['channel'] !== $s['type'] . '_listing' || $listing['store_id'] !== $definition['store_id']) {
            throw new LocalizedException(__('Use the same store and marketplace for the listing and update profiles.'));
        }
        return $s;
    }

    public static function binding(array $s): string
    {
        return hash('sha256', Options::json([$s['name'], $s['fingerprint'], $s['listing_profile_id'], $s['profile_id']]));
    }

    public static function verify(array $s, array $profile, array $run): void
    {
        $binding = $run['summary']['listing_source'] ?? '';
        $name = $profile['definition']['listing_source'] ?? '';
        if (($binding !== '' || $name !== '') && (!isset($s['listing_profile_id']) || $name !== $s['name']
            || !hash_equals(self::binding($s), $binding))) {
            throw new Failure('listing_source_changed', false, true);
        }
    }

    public function rows(iterable $rows, ?array $source, int $store): \Generator
    {
        if ($source === null) {
            yield from $rows;
            return;
        }
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 200) {
                yield from $this->attach($batch, $source, $store);
                $batch = [];
            }
        }
        if ($batch) {
            yield from $this->attach($batch, $source, $store);
        }
    }

    private function attach(array $rows, array $s, int $store): \Generator
    {
        $ids = $this->journal->active($s['listing_profile_id'], $s['fingerprint'], $store, array_column($rows, 'sku'));
        foreach ($rows as $row) {
            $row['_listing_id'] = $ids[$row['sku']] ?? null;
            yield $row;
        }
    }
}
