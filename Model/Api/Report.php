<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Api;

/** Project only the operational data used by the REST reports. */
final class Report
{
    public static function preview(array $preview): array
    {
        $samples = [];
        foreach ($preview['samples'] as $sample) {
            $samples[] = [
                'product_id' => $sample['entity_id'],
                'status' => $sample['status'],
                'fields' => array_keys($sample['row']),
                'issues' => array_map(
                    static fn(array $issue): array => array_intersect_key(
                        $issue,
                        ['code' => true, 'field' => true, 'severity' => true]
                    ),
                    $sample['issues']
                ),
            ];
        }
        return [
            'counts' => $preview['counts'],
            'issue_counts' => $preview['codes'],
            'coverage' => $preview['coverage'],
            'samples' => $samples,
        ];
    }

    public static function verification(array $report): array
    {
        return array_intersect_key(
            $report,
            ['scope' => true, 'checks' => true, 'counts' => true, 'blockers' => true]
        );
    }

    public static function status(array $profile, ?array $latest, ?array $progress): array
    {
        $run = $latest === null ? null : [
            'id' => (int)$latest['id'],
            'revision' => (int)$latest['revision'],
            'mode' => $latest['mode'],
            'status' => $latest['status'],
            'started_at' => $latest['started_at'],
            'finished_at' => $latest['finished_at'],
            'counts' => $latest['summary']['counts'] ?? [],
            'issue_counts' => $latest['summary']['codes'] ?? [],
        ];
        return [
            'queued' => $profile['queued'],
            'next_run' => $profile['next_run'],
            'published_run_id' => $profile['published_id'] === null ? null : (int)$profile['published_id'],
            'latest_run' => $run,
            'progress' => $progress === null ? null : array_intersect_key($progress, [
                'run_id' => true, 'phase' => true, 'processed' => true,
                'total' => true, 'stop_requested' => true, 'updated_at' => true,
            ]),
        ];
    }

    public static function delivery(int $runId, array $report): array
    {
        return ['requested_run_id' => $runId] + array_intersect_key($report, [
            'staged_run_id' => true, 'uploaded_run_id' => true,
            'counts' => true, 'retry_at' => true, 'updated_at' => true,
        ]);
    }
}
