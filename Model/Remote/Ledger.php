<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Ledger
{
    private const CONNECTION = 'kramkit_feed_remote';
    private const ITEM = 'kramkit_feed_remote_item';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function connection(array $settings, bool $create = false): ?array
    {
        $table = $this->table(self::CONNECTION);
        $where = [
            'profile_id = ?' => $settings['profile_id'],
            'name = ?' => $settings['name'],
            'fingerprint = ?' => $settings['fingerprint'],
        ];
        $query = $this->db()->select()->from($table);
        foreach ($where as $condition => $value) {
            $query->where($condition, $value);
        }
        $row = $this->db()->fetchRow($query);
        if (!$row && $create) {
            $this->db()->insert($table, [
                'profile_id' => $settings['profile_id'],
                'name' => $settings['name'],
                'fingerprint' => $settings['fingerprint'],
            ]);
            $row = $this->db()->fetchRow($query);
        }
        return $row ?: null;
    }

    public function update(int $id, array $values): void
    {
        $this->db()->update($this->table(self::CONNECTION), $values + ['updated_at' => self::now()], ['id = ?' => $id]);
    }

    public function stage(int $remote, int $run, iterable $products): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $count = 0;
            $batch = [];
            $keys = new \PDO('sqlite:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $keys->exec('CREATE TABLE seen (hash TEXT PRIMARY KEY) WITHOUT ROWID');
            $keys->beginTransaction();
            $seen = $keys->prepare('INSERT OR IGNORE INTO seen VALUES (?)');
            foreach ($products as $sku => $payload) {
                $sku = (string)$sku;
                $key = hash('sha256', $sku);
                $seen->execute([$key]);
                if ($seen->rowCount() !== 1) {
                    throw new Failure('duplicate_offer_id', false, true);
                }
                $batch[$key] = [
                    'remote_id' => $remote, 'sku_hash' => $key, 'sku' => $sku, 'run_id' => $run,
                    'desired_hash' => hash('sha256', $payload), 'payload' => $payload, 'state' => 'queued',
                    'error_code' => null, 'attempts' => 0, 'retry_at' => null,
                ];
                if (++$count % 100 === 0) {
                    $this->saveBatch($remote, $batch);
                    $batch = [];
                }
            }
            $keys->commit();
            if (!$count) {
                throw new Failure('empty_offer_snapshot', false, true);
            }
            if ($batch) {
                $this->saveBatch($remote, $batch);
            }
            $this->update($remote, ['staged_run_id' => $run]);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function saveBatch(int $remote, array $batch): void
    {
        $db = $this->db();
        $table = $this->table(self::ITEM);
        $query = $db->select()->from($table)
            ->where('remote_id = ?', $remote)->where('sku_hash IN (?)', array_keys($batch));
        foreach ($db->fetchAll($query) as $old) {
            $key = $old['sku_hash'];
            $same = $batch[$key]['desired_hash'] === $old['desired_hash'];
            if ($old['handle'] !== null || ($same && $old['state'] !== 'deleted')) {
                foreach (['state', 'error_code', 'attempts', 'retry_at'] as $field) {
                    $batch[$key][$field] = $old[$field];
                }
            } elseif ($old['applied_hash'] !== null && Payload::commercialChange($old['payload'], $batch[$key]['payload'])) {
                $batch[$key]['state'] = 'urgent';
            }
        }
        $db->insertOnDuplicate($table, array_values($batch), [
            'run_id', 'desired_hash', 'payload', 'state', 'error_code', 'attempts', 'retry_at',
        ]);
    }

    public function pending(int $remote, int $limit): array
    {
        return $this->db()->fetchCol($this->db()->select()->distinct()
            ->from($this->table(self::ITEM), ['handle'])
            ->where('remote_id = ?', $remote)->where('handle IS NOT NULL')
            ->where('state IN (?)', ['pending', 'deleting'])
            ->where('retry_at IS NULL OR retry_at <= ?', self::now())->limit($limit));
    }

    public function batch(int $remote, string $handle): array
    {
        return $this->db()->fetchAll($this->items($remote)->where('handle = ?', $handle));
    }

    public function confirmations(int $remote, ?string $sku, bool $any = false): array
    {
        $query = $this->items($remote);
        if ($any) {
            $query->where("state = 'confirming' OR handle IS NOT NULL")->limit(1);
        } else {
            $query->where('state = ?', 'confirming')->where('retry_at IS NULL OR retry_at <= ?', self::now())
                ->order('retry_at ASC')->limit(10);
        }
        if ($sku !== null) {
            $query->where('sku_hash = ?', hash('sha256', $sku));
        }
        return $this->db()->fetchAll($query);
    }

    public function work(int $remote, int $run, bool $refresh, int $limit, ?string $sku = null): array
    {
        $select = $this->items($remote)->where('run_id = ?', $run)
            ->where('handle IS NULL')->where('retry_at IS NULL OR retry_at <= ?', self::now());
        if ($sku !== null) {
            $select->where('sku_hash = ?', hash('sha256', $sku));
        }
        if ($refresh) {
            $select->where(
                'state IN (?) OR (state = \'applied\' AND applied_at < ' . $this->db()->quote(self::ago(21 * 86400)) . ')',
                ['urgent', 'queued', 'retry']
            );
        } else {
            $select->where('state IN (?)', ['urgent', 'queued', 'retry']);
        }
        $select->order([new \Zend_Db_Expr("CASE WHEN state = 'urgent' THEN 0 WHEN state = 'applied' THEN 2 ELSE 1 END"),
            'applied_at ASC', 'sku_hash ASC'])->limit($limit);
        return $this->db()->fetchAll($select);
    }

    public function nextObservation(int $remote, int $run, int $limit): array
    {
        $query = $this->items($remote)->where('run_id = ?', $run)->where('state = ?', 'applied')
            ->where('applied_at <= ?', self::ago(180))
            ->where('observed_at IS NULL OR observed_at < applied_at OR observed_at <= ?', self::ago(86400))
            ->order(['observed_at ASC', 'applied_at ASC'])->limit($limit);
        return $this->db()->fetchAll($query);
    }

    public function isolated(int $remote, int $run, int $limit): array
    {
        $query = $this->items($remote)->where('run_id = ?', $run)->where('state = ?', 'isolate')
            ->order('sku_hash ASC')->limit($limit);
        return $this->db()->fetchAll($query);
    }

    public function item(int $remote, string $sku): ?array
    {
        $item = $this->db()->fetchRow($this->items($remote)->where('sku_hash = ?', hash('sha256', $sku)));
        return $item ?: null;
    }

    public function changeItems(int $remote, array $rows, callable $values): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            foreach ($rows as $item) {
                $this->change($remote, $item['sku'], $values($item));
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function change(int $remote, string $sku, array $values): void
    {
        $this->db()->update($this->table(self::ITEM), $values, ['remote_id = ?' => $remote, 'sku_hash = ?' => hash('sha256', $sku)]);
    }

    public function reset(int $remote, int $run, bool $baseline, ?string $sku, bool $market = false): void
    {
        $where = ['remote_id = ?' => $remote, 'run_id = ?' => $run, 'handle IS NULL'];
        if ($market) {
            $where['state != ?'] = 'confirming';
        }
        if (!$baseline) {
            $where['state IN (?)'] = $market ? ['failed', 'retry', 'unconfirmed'] : ['failed', 'retry', 'isolate'];
        }
        if ($sku !== null) {
            $where['sku_hash = ?'] = hash('sha256', $sku);
        }
        $this->db()->update($this->table(self::ITEM), [
            'state' => $baseline ? 'queued' : 'urgent', 'error_code' => null, 'attempts' => 0, 'retry_at' => null,
        ], $where);
    }

    public function counts(int $remote, int $run): array
    {
        $group = new \Zend_Db_Expr(
            "CASE WHEN handle IS NOT NULL OR state = 'deleted' THEN state WHEN run_id = " . $run . " THEN state ELSE 'absent' END"
        );
        $query = $this->db()->select()->from($this->table(self::ITEM), [
            'state' => $group, 'number' => new \Zend_Db_Expr('COUNT(*)'),
        ])->where('remote_id = ?', $remote)->group($group);
        return array_map('intval', $this->db()->fetchPairs($query));
    }

    public function errors(int $remote, int $run): array
    {
        $query = $this->db()->select()->from($this->table(self::ITEM), ['sku', 'error_code', 'state', 'retry_at'])
            ->where('remote_id = ?', $remote)->where('run_id = ?', $run)
            ->where('error_code IS NOT NULL')->order('sku_hash ASC')->limit(25);
        return $this->db()->fetchAll($query);
    }

    private function items(int $remote): \Magento\Framework\DB\Select
    {
        return $this->db()->select()->from($this->table(self::ITEM))->where('remote_id = ?', $remote);
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function ago(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() - $seconds);
    }
}
