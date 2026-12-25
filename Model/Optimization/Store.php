<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Optimization;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Store
{
    private const JOB = 'kramkit_feed_optimization';
    private const ITEM = 'kramkit_feed_optimization_item';
    private const EXPORT_PAGE = 250;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function find(int $profile, int $revision, int $run, string $mode): ?int
    {
        $id = $this->db()->fetchOne($this->db()->select()->from($this->table(self::JOB), 'id')
            ->where('profile_id = ?', $profile)->where('revision = ?', $revision)->where('run_id = ?', $run)->where('mode = ?', $mode));
        return $id ? (int)$id : null;
    }

    public function create(int $profile, int $revision, int $run, string $mode, array $checkpoint): int
    {
        $this->db()->insert($this->table(self::JOB), [
            'profile_id' => $profile, 'revision' => $revision, 'run_id' => $run, 'mode' => $mode,
            'state' => 'queued', 'updated_at' => $this->now(), 'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
        ]);
        return (int)$this->db()->lastInsertId();
    }

    public function get(int $id, bool $withCheckpoint = false): array
    {
        $fields = ['id', 'profile_id', 'revision', 'run_id', 'mode', 'state', 'cursor', 'scanned', 'issue', 'updated_at'];
        if ($withCheckpoint) {
            $fields[] = 'checkpoint';
        }
        $row = $this->db()->fetchRow($this->db()->select()->from($this->table(self::JOB), $fields)->where('id = ?', $id));
        if (!$row) {
            throw new LocalizedException(__('Optimization job not found.'));
        }
        if ($withCheckpoint) {
            $row['checkpoint'] = json_decode($row['checkpoint'], true, 16, JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    public function due(bool $openAiAllowed): ?int
    {
        $query = $this->db()->select()->from($this->table(self::JOB), 'id')->where('state = ?', 'queued');
        if (!$openAiAllowed) {
            $query->where('mode <> ?', Recommendations::OPENAI);
        }
        $id = $this->db()->fetchOne($query->order(['updated_at ASC', 'id ASC'])->limit(1));
        return $id ? (int)$id : null;
    }

    public function recent(int $profileId): array
    {
        $query = $this->db()->select()->from($this->table(self::JOB), 'id')
            ->where('profile_id = ?', $profileId)->order('id DESC')->limit(10);
        return array_map('intval', $this->db()->fetchCol($query));
    }

    public function change(int $id, string $state, ?string $issue = null): void
    {
        $this->db()->update($this->table(self::JOB), [
            'state' => $state, 'issue' => $issue, 'updated_at' => $this->now(),
        ], ['id = ?' => $id]);
    }

    public function savePage(array $job, array $drafts, int $cursor, int $scanned, bool $complete): void
    {
        $this->transaction(function () use ($job, $drafts, $cursor, $scanned, $complete): void {
            $now = $this->now();
            if ($drafts) {
                $items = [];
                foreach ($drafts as $draft) {
                    $items[] = $draft + [
                        'job_id' => (int)$job['id'], 'sku_hash' => hash('sha256', $draft['sku']),
                        'state' => 'pending', 'updated_at' => $now,
                    ];
                }
                $this->db()->insertOnDuplicate($this->table(self::ITEM), $items, ['sku_hash']);
            }
            $this->db()->update($this->table(self::JOB), [
                'cursor' => $cursor, 'scanned' => $scanned, 'issue' => null,
                'state' => $complete ? 'ready' : 'queued', 'updated_at' => $now,
            ], ['id = ?' => (int)$job['id']]);
        });
    }

    public function counts(int $job): array
    {
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        $query = $this->db()->select()->from($this->table(self::ITEM), ['state', 'total' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('job_id = ?', $job)->group('state');
        foreach ($this->db()->fetchPairs($query) as $state => $count) {
            $counts[$state] = (int)$count;
        }
        return $counts;
    }

    public function page(int $job, int $after, int $limit = self::EXPORT_PAGE): array
    {
        return $this->db()->fetchAll($this->db()->select()->from($this->table(self::ITEM), [
            'id', 'sku', 'state', 'old_title', 'old_description', 'title', 'description',
        ])->where('job_id = ?', $job)->where('id > ?', $after)->order('id ASC')->limit(max(1, min(self::EXPORT_PAGE, $limit))));
    }

    public function selected(int $job, array $skus): array
    {
        $hashes = array_map(static fn(string $sku): string => hash('sha256', $sku), $skus);
        $query = $this->db()->select()->from($this->table(self::ITEM), ['id', 'sku', 'title', 'description'])
            ->where('job_id = ?', $job)->where('sku_hash IN (?)', $hashes)->where('state = ?', 'pending');
        $rows = $this->db()->fetchAll($query);
        if (count($rows) !== count($skus) || array_diff($skus, array_column($rows, 'sku'))) {
            throw new LocalizedException(__('Every selected SKU must have a pending suggestion in this job.'));
        }
        return $rows;
    }

    public function decide(int $job, array $rows, bool $approve): void
    {
        $count = $this->db()->update($this->table(self::ITEM), [
            'state' => $approve ? 'approved' : 'rejected', 'updated_at' => $this->now(),
        ], ['job_id = ?' => $job, 'id IN (?)' => array_column($rows, 'id'), 'state = ?' => 'pending']);
        if ($count !== count($rows)) {
            throw new LocalizedException(__('An optimization suggestion changed while reviewing it.'));
        }
    }

    public function advanceReview(int $job, array $checkpoint, int $revision): void
    {
        $checkpoint['review_revision'] = $revision;
        $count = $this->db()->update($this->table(self::JOB), [
            'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR), 'updated_at' => $this->now(),
        ], ['id = ?' => $job, 'state = ?' => 'ready']);
        if ($count !== 1) {
            throw new LocalizedException(__('The optimization job changed while reviewing suggestions.'));
        }
    }

    private function transaction(callable $action): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $action();
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /** @return AdapterInterface&\Zend_Db_Adapter_Abstract */
    private function db(): AdapterInterface
    {
        /** @var AdapterInterface&\Zend_Db_Adapter_Abstract $connection */
        $connection = $this->resource->getConnection();
        return $connection;
    }
}
