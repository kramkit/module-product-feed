<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Publication;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/** Progress lives on the running row, independently of the worker's per-profile advisory lock. */
class Control
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function progress(int $profileId): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table(), ['id', 'summary', 'started_at'])
            ->where('profile_id = ?', $profileId)->where('status = ?', 'running')->order('id DESC')->limit(1));
        if (!$row) {
            return null;
        }
        $summary = json_decode($row['summary'], true, 32, JSON_THROW_ON_ERROR);
        return [
            'run_id' => (int)$row['id'], 'phase' => $summary['phase'] ?? 'starting',
            'processed' => (int)($summary['processed'] ?? 0), 'total' => (int)($summary['total'] ?? 0),
            'stop_requested' => !empty($summary['stop_requested']), 'updated_at' => $summary['updated_at'] ?? $row['started_at'],
        ];
    }

    public function stop(int $profileId, int $runId): bool
    {
        $db = $this->resource->getConnection();
        $changed = $db->update($this->table(), [
            'summary' => new \Zend_Db_Expr("JSON_SET(summary, '$.stop_requested', 1)"),
        ], ['id = ?' => $runId, 'profile_id = ?' => $profileId, 'status = ?' => 'running']);
        if ($changed) {
            return true;
        }
        $current = $this->progress($profileId);
        return $current && $current['run_id'] === $runId && $current['stop_requested'];
    }

    public function checkpoint(int $profileId, int $runId, string $phase, int $processed = 0, int $total = 0): void
    {
        $db = $this->resource->getConnection();
        $stamp = $db->quote(gmdate('Y-m-d H:i:s'));
        $phase = $db->quote($phase);
        $updated = $db->update($this->table(), [
            'summary' => new \Zend_Db_Expr("JSON_SET(summary, '$.phase', $phase, '$.processed', $processed,"
                . " '$.total', $total, '$.updated_at', $stamp)"),
        ], ['id = ?' => $runId, 'profile_id = ?' => $profileId, 'status = ?' => 'running',
            "JSON_EXTRACT(summary, '$.stop_requested') IS NULL"]);
        if (!$updated) {
            $current = $this->progress($profileId);
            if (!$current || $current['run_id'] !== $runId) {
                throw new LocalizedException(__('The export is no longer active.'));
            }
            if ($current['stop_requested']) {
                throw new Stopped();
            }
        }
    }

    public function track(iterable $products, int $profileId, int $runId, string $phase, int $total = 0): \Generator
    {
        $count = 0;
        $this->checkpoint($profileId, $runId, $phase, 0, $total);
        foreach ($products as $product) {
            yield $product;
            if (++$count % 500 === 0) {
                $this->checkpoint($profileId, $runId, $phase, $count, $total);
            }
        }
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_feed_run');
    }
}
