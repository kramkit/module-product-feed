<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Campaign;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Service;
use Magento\Framework\Exception\LocalizedException;
use PDO;

class Report
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $files,
        private readonly Service $remote
    ) {
    }

    public function run(int $id, ?string $csv, ?string $connection, ?string $from, ?string $to): array
    {
        $source = ['type' => 'publication_only'];
        $metrics = [];
        $notes = [(string)__('Keep assignment settings stable across the measurement window.')];
        if ($connection !== null) {
            $remote = $this->remote->insights($id, $connection, (string)$from, (string)$to);
            $source = ['type' => 'google_merchant', 'scope' => $remote['scope'], 'from' => $remote['from'],
                'to' => $remote['to'], 'truncated' => $remote['truncated']];
            $metrics = Metrics::google($remote);
            $notes[] = (string)__('Google totals span all reported marketing methods for matched SKUs in the account.');
            $notes[] = (string)__('Use a metrics CSV to include revenue or spend.');
            if ($remote['truncated']) {
                $notes[] = (string)__('Google returned a partial report. Rates and totals cover the returned rows.');
            }
        } elseif ($csv !== null) {
            $metrics = Metrics::csv($csv);
            $source = ['type' => 'local_csv'];
            $notes[] = (string)__('Use the same dates, campaign scope and attribution rules for every SKU in the CSV.');
        }

        return $this->compare($id, $source, $metrics, $notes);
    }

    public function fromEditor(int $id, int $expected, string $text): array
    {
        $empty = trim($text) === '';
        return $this->compare(
            $id,
            ['type' => $empty ? 'publication_only' : 'pasted_csv'],
            $empty ? [] : Metrics::pasted($text),
            [(string)__('Compare offers over the same period and campaign scope. Check coverage before interpreting rates.')],
            $expected
        );
    }

    private function compare(int $id, array $source, array $metrics, array $notes, ?int $expected = null): array
    {
        return $this->profiles->locked($id, function (array $profile) use ($id, $source, $metrics, $notes, $expected): array {
            $publication = (int)$profile['published_id'];
            if ($expected !== null && $publication !== $expected) {
                throw new LocalizedException(__('The publication changed. Reload this profile and review the reporting window.'));
            }
            if ($publication < 1) {
                throw new LocalizedException(__('Publish this profile before comparing campaign cohorts.'));
            }
            $run = $this->profiles->run($publication);
            if ((int)$run['profile_id'] !== $id || !$this->files->intact($run)) {
                throw new LocalizedException(__('The current publication could not be verified.'));
            }
            $assignment = $run['summary']['campaign_assignment'] ?? null;
            if ($assignment === null && (int)$run['revision'] !== (int)$profile['revision']) {
                throw new LocalizedException(__('Publish the saved profile before comparing campaign cohorts.'));
            }
            $campaign = new Campaign(
                $assignment === null ? $profile['definition'] : $assignment + [
                    'channel' => $run['summary']['channel'],
                ]
            );
            $stream = @fopen($this->files->path($publication, 'offers.jsonl'), 'rb');
            if (!$stream) {
                throw new LocalizedException(__('Could not open the verified publication snapshot.'));
            }
            try {
                $counts = self::summarize($stream, $campaign, $metrics);
            } finally {
                fclose($stream);
            }
            if ($campaign->experimentKey() !== '') {
                $notes[] = (string)__(
                    'Cohorts reflect assignment. Missing data or excess length can leave the original title in use.'
                );
            }
            if ($source['type'] !== 'publication_only') {
                $notes[] = (string)__('CTR uses offers measured on both impressions and clicks.');
                $notes[] = (string)__('ROAS uses offers measured on both revenue and spend in the same currency.');
                $notes[] = (string)__('The sample counts show how many offers contribute to each metric.');
                if ($counts['unmatched_metric_offers'] > 0) {
                    $notes[] = (string)__('Totals include only metric SKUs that match the current publication.');
                }
            } else {
                $notes[] = (string)__('Supply aggregate metrics to measure traffic or revenue.');
            }
            return [
                'profile_id' => $id, 'published_run_id' => $publication, 'revision' => (int)$run['revision'],
                'published_at_utc' => $run['summary']['decision_at'] ?? $run['finished_at'] ?? null,
                'experiment_key' => $campaign->experimentKey() ?: null,
                'metrics_source' => $source,
                ...$counts,
                'notes' => $notes,
            ];
        });
    }

    /** @param resource $stream */
    public static function summarize($stream, Campaign $campaign, array $metrics): array
    {
        $cohorts = array_fill_keys($campaign->experimentKey() === '' ? ['all'] : ['control', 'variant'], [
            'offers' => 0, 'assignment_units' => 0, 'offers_with_metrics' => 0,
            'impressions' => null, 'clicks' => null, 'offers_with_impressions' => 0, 'offers_with_clicks' => 0,
            'offers_with_ctr_inputs' => 0, 'ctr_impressions' => 0, 'ctr_clicks' => 0, 'ctr_percent' => null,
            'money_by_currency' => [],
        ]);
        // The private SQLite scratch file is deleted when this connection closes.
        $db = new PDO('sqlite:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE units (unit TEXT PRIMARY KEY) WITHOUT ROWID');
        $claim = $db->prepare('INSERT OR IGNORE INTO units VALUES (?)');
        $db->beginTransaction();
        while (($line = fgets($stream, 262145)) !== false) {
            if (!str_ends_with($line, "\n")) {
                throw new LocalizedException(__('A published offer exceeds the row limit or is truncated.'));
            }
            $offer = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (
                !is_string($offer['id'] ?? null) || $offer['id'] === ''
                || (isset($offer['item_group_id']) && !is_string($offer['item_group_id']))
            ) {
                throw new LocalizedException(__('A published offer is missing its SKU or has an invalid group.'));
            }
            $sku = $offer['id'];
            $cohort = $campaign->cohort($offer);
            ++$cohorts[$cohort]['offers'];
            $claim->execute([$campaign->assignmentUnit($offer)]);
            $cohorts[$cohort]['assignment_units'] += $claim->rowCount();
            if (isset($metrics[$sku])) {
                self::addMetrics($cohorts[$cohort], $metrics[$sku]);
                unset($metrics[$sku]);
            }
        }
        if (!feof($stream)) {
            throw new LocalizedException(__('Could not read the verified publication snapshot.'));
        }
        $db->commit();
        foreach ($cohorts as &$cohort) {
            if ($cohort['ctr_impressions'] > 0) {
                $cohort['ctr_percent'] = round(100 * $cohort['ctr_clicks'] / $cohort['ctr_impressions'], 4);
            }
            if ($cohort['offers_with_ctr_inputs'] === 0) {
                $cohort['ctr_impressions'] = $cohort['ctr_clicks'] = null;
            }
            ksort($cohort['money_by_currency']);
            foreach ($cohort['money_by_currency'] as &$totals) {
                if ($totals['roas_spend'] > 0) {
                    $totals['roas'] = round($totals['roas_revenue'] / $totals['roas_spend'], 4);
                }
                foreach (['revenue', 'spend', 'roas_revenue', 'roas_spend'] as $field) {
                    if ($totals[$field] !== null) {
                        $totals[$field] = round($totals[$field], 6);
                    }
                }
            }
            unset($totals);
        }
        unset($cohort);
        $gap = null;
        if (isset($cohorts['variant']['ctr_percent'], $cohorts['control']['ctr_percent'])) {
            $gap = round($cohorts['variant']['ctr_percent'] - $cohorts['control']['ctr_percent'], 4);
        }
        return ['cohorts' => $cohorts, 'unmatched_metric_offers' => count($metrics), 'ctr_gap_percentage_points' => $gap];
    }

    private static function addMetrics(array &$cohort, array $metrics): void
    {
        if (
            $metrics['impressions'] === null && $metrics['clicks'] === null
            && $metrics['revenue'] === null && $metrics['spend'] === null
        ) {
            return;
        }
        ++$cohort['offers_with_metrics'];
        foreach (['impressions', 'clicks'] as $key) {
            if ($metrics[$key] !== null) {
                $cohort[$key] = ($cohort[$key] ?? 0) + $metrics[$key];
                ++$cohort['offers_with_' . $key];
            }
        }
        if ($metrics['impressions'] !== null && $metrics['clicks'] !== null) {
            ++$cohort['offers_with_ctr_inputs'];
            $cohort['ctr_impressions'] += $metrics['impressions'];
            $cohort['ctr_clicks'] += $metrics['clicks'];
        }
        if ($metrics['revenue'] === null && $metrics['spend'] === null) {
            return;
        }

        $currency = $metrics['currency'];
        $cohort['money_by_currency'][$currency] ??= [
            'revenue' => null, 'spend' => null, 'offers_with_revenue' => 0, 'offers_with_spend' => 0,
            'offers_with_roas_inputs' => 0, 'roas_revenue' => null, 'roas_spend' => null, 'roas' => null,
        ];
        $totals = &$cohort['money_by_currency'][$currency];
        foreach (['revenue', 'spend'] as $key) {
            if ($metrics[$key] !== null) {
                $totals[$key] = ($totals[$key] ?? 0) + $metrics[$key];
                ++$totals['offers_with_' . $key];
            }
        }
        if ($metrics['revenue'] !== null && $metrics['spend'] !== null) {
            ++$totals['offers_with_roas_inputs'];
            $totals['roas_revenue'] = ($totals['roas_revenue'] ?? 0) + $metrics['revenue'];
            $totals['roas_spend'] = ($totals['roas_spend'] ?? 0) + $metrics['spend'];
        }
    }
}
