<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Diagnostics;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Pilot
{
    private const MAX_AGE = 86400;
    private const MAX_RECORD_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly StoreManagerInterface $stores,
        private readonly Verifier $verifier
    ) {
    }

    public function run(int $id): array
    {
        $report = ['scope' => [], 'checks' => [], 'blockers' => []];
        try {
            $profile = $this->profiles->get($id);
        } catch (LocalizedException) {
            return $this->blocked($report, 'profile_unavailable', 'Select an existing saved feed profile.');
        }
        $definition = $profile['definition'];
        $storeId = (int)($definition['store_id'] ?? 0);
        $revision = (int)($profile['revision'] ?? 0);
        $runId = (int)($profile['published_id'] ?? 0);
        $channel = $definition['channel'] ?? '';
        $format = $definition['format'] ?? '';
        if ((int)$profile['id'] !== $id || $revision < 1 || !isset(Presets::all()[$channel], Presets::formats()[$format])) {
            return $this->blocked($report, 'invalid_profile_scope', 'Correct and save the feed profile configuration.');
        }
        $report['scope'] = ['channel' => $channel, 'format' => $format, 'revision' => $revision];
        try {
            $store = $storeId > 0 ? $this->stores->getStore($storeId) : null;
        } catch (LocalizedException) {
            $store = null;
        }
        if (!$store || (int)$store->getId() !== $storeId || !(bool)$store->getIsActive()) {
            return $this->blocked($report, 'inactive_store_view', 'Select an enabled storefront store view and publish its feed.');
        }
        $report['checks']['active_store_view'] = true;
        if ($runId < 1) {
            return $this->blocked($report, 'publication_missing', 'Generate and publish the selected profile. Approve it if review is enabled.');
        }
        try {
            $run = $this->profiles->run($runId);
        } catch (LocalizedException) {
            return $this->blocked($report, 'publication_missing', 'Generate and publish the selected profile again.');
        }
        $summary = $run['summary'] ?? [];
        if ((int)$run['id'] !== $runId || (int)$run['profile_id'] !== $id || (int)$run['revision'] !== $revision
            || (int)($summary['store_id'] ?? 0) !== $storeId || ($summary['channel'] ?? null) !== $channel
            || ($summary['format'] ?? null) !== $format
        ) {
            return $this->blocked($report, 'publication_scope_mismatch', 'Publish the current revision for this store view, channel and format.');
        }
        if ($run['status'] !== 'published' || !in_array($run['mode'], ['generate', 'refresh'], true)) {
            return $this->blocked($report, 'publication_unapproved', 'Select a completed publication and approve it if review is enabled.');
        }
        $report['checks']['publication_scope'] = true;

        $now = time();
        $finished = $this->timestamp($run['finished_at'] ?? null);
        $decision = $this->timestamp($summary['decision_at'] ?? null);
        if (!empty($definition['review_required']) && ($decision === null || $finished === null || $decision < $finished || $decision > $now)) {
            return $this->blocked($report, 'publication_unapproved', 'Approve a freshly generated candidate for the current revision.');
        }
        $report['checks']['approval'] = !empty($definition['review_required']) ? 'manual' : 'automatic';
        $full = $summary['full_at'] ?? null;
        if (!is_int($full) || $finished === null || $full > $finished || $finished > $now || $full < $now - self::MAX_AGE) {
            return $this->blocked($report, 'publication_stale', 'Generate a full feed for the current revision and publish it before running the pilot.');
        }
        $report['checks']['full_scan_age_seconds'] = $now - $full;

        $counts = $this->counts($summary['counts'] ?? []);
        if ($counts === null) {
            return $this->blocked($report, 'invalid_audit_summary', 'Generate a fresh publication with a complete audit summary.');
        }
        $report['counts'] = $counts;
        $qualityIssue = $this->qualityIssue($definition, $summary, $counts);
        if ($qualityIssue !== null) {
            return $this->blocked($report, $qualityIssue, 'Review feed audit coverage and publication limits, correct the underlying issues, and publish again.');
        }
        $report['checks']['quality_guards'] = true;

        foreach (['feed_hash', 'offers_hash'] as $digest) {
            if (!is_string($summary[$digest] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $summary[$digest])) {
                return $this->blocked($report, 'publication_checksum_missing', 'Generate a new publication with both artifact checksums.');
            }
        }
        if (!$this->artifacts->intact($run)) {
            return $this->blocked($report, 'publication_checksum_mismatch', 'Restore the published artifacts from a verified backup or generate and publish them again.');
        }
        $report['checks']['artifact_checksums'] = true;
        $layout = $definition['layout'] ?? '';
        $feedPath = $this->artifacts->path($runId, 'feed.' . $format);
        try {
            $this->verifier->verify($feedPath, $channel, $format, $counts['eligible'], $layout);
        } catch (LocalizedException) {
            return $this->blocked($report, 'feed_syntax_or_count_invalid', 'Validate the profile columns and regenerate the feed.');
        }
        $feedHash = @hash_file('sha256', $feedPath);
        if ($feedHash === false || !hash_equals($summary['feed_hash'], $feedHash)) {
            return $this->blocked($report, 'feed_integrity_failed', 'Restore or regenerate the verified feed, then run the pilot again.');
        }
        $report['checks']['feed_rows'] = $counts['eligible'];
        $snapshotIssue = $this->snapshotIssue($runId, $channel, $format, $layout, $counts['eligible'], $summary['offers_hash']);
        if ($snapshotIssue !== null) {
            return $this->blocked($report, $snapshotIssue, 'Regenerate and publish the feed and its canonical offer snapshot together.');
        }
        $report['checks']['snapshot_rows'] = $counts['eligible'];

        $current = $this->profiles->get($id);
        if ((int)$current['published_id'] !== $runId || (int)$current['revision'] !== $revision) {
            return $this->blocked($report, 'publication_changed', 'Run the pilot again after the current publication finishes.');
        }
        return ['status' => 'ready'] + $report;
    }

    private function counts(mixed $counts): ?array
    {
        $result = [];
        foreach (['eligible', 'rejected', 'errors', 'warnings'] as $field) {
            $value = $counts[$field] ?? null;
            if (!is_int($value) || $value < 0) {
                return null;
            }
            $result[$field] = $value;
        }
        return $result;
    }

    private function qualityIssue(array $definition, array $summary, array $counts): ?string
    {
        $eligible = $counts['eligible'];
        if ($eligible < max(1, (int)($definition['min_offers'] ?? 1))) {
            return 'too_few_offers';
        }
        if (100 * $eligible < ($eligible + $counts['rejected']) * (int)($definition['min_percent'] ?? 0)) {
            return 'low_offer_coverage';
        }
        if ((!empty($definition['strict']) || !empty($summary['strict'])) && $counts['errors'] > 0) {
            return 'strict_audit_errors';
        }
        $comparison = $summary['comparison'] ?? [];
        if (!empty($comparison['currency'])) {
            return 'publication_currency_changed';
        }
        foreach (['removed' => 'max_removed', 'large_price' => 'max_price_changes', 'stock' => 'max_stock_changes'] as $key => $limit) {
            $base = $comparison[$key === 'removed' ? 'previous' : 'compared'] ?? 0;
            if ($base > 0 && ($comparison[$key] ?? 0) * 100 > $base * ($definition[$limit] ?? 100)) {
                return 'publication_change_limit_exceeded';
            }
        }
        $quality = $summary['quality'] ?? [];
        foreach (array_filter(explode("\n", $definition['quality_limits'] ?? '')) as $limit) {
            [$field, $minimum] = array_pad(explode('=', $limit, 2), 2, '');
            $valid = $quality['valid'][$field] ?? null;
            $total = $quality['offers'] ?? null;
            if (!is_int($valid) || !is_int($total) || $valid < 0 || $total < 1 || $valid > $total
                || !ctype_digit($minimum) || 100 * $valid < (int)$minimum * $total
            ) {
                return 'published_field_coverage_below_limit';
            }
        }
        return ($summary['reason'] ?? null) !== '' || !empty($quality['below']) ? 'publication_quality_blocked' : null;
    }

    private function snapshotIssue(int $run, string $channel, string $format, string $layout, int $expected, string $hash): ?string
    {
        $fields = Layout::resolve($channel, $format, $layout)['fields'] + ['_entity_id' => true];
        $required = array_unique(['id', ...Presets::get($channel)['required']]);
        $stream = @fopen($this->artifacts->path($run, 'offers.jsonl'), 'rb');
        if ($stream === false) {
            return 'offer_snapshot_unavailable';
        }
        try {
            $checksum = hash_init('sha256');
            $count = 0;
            while (($line = fgets($stream, self::MAX_RECORD_BYTES + 1)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    return 'invalid_offer_snapshot';
                }
                hash_update($checksum, $line);
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($row) || array_is_list($row) || array_diff_key($row, $fields)
                    || array_filter($row, 'is_string') !== $row
                ) {
                    return 'invalid_offer_snapshot';
                }
                foreach ($required as $field) {
                    if (Fields::isBlank($row[$field] ?? '')) {
                        return 'invalid_offer_snapshot';
                    }
                }
                if (++$count > $expected) {
                    return 'offer_snapshot_count_mismatch';
                }
            }
            if (!feof($stream) || !hash_equals($hash, hash_final($checksum))) {
                return 'offer_snapshot_integrity_failed';
            }
            return $count === $expected ? null : 'offer_snapshot_count_mismatch';
        } catch (JsonException) {
            return 'invalid_offer_snapshot';
        } finally {
            fclose($stream);
        }
    }

    private function timestamp(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $value ? $date->getTimestamp() : null;
    }

    private function blocked(array $report, string $code, string $nextStep): array
    {
        $report['blockers'][] = ['code' => $code, 'next_step' => $nextStep];
        return ['status' => 'blocked'] + $report;
    }
}
