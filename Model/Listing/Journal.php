<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\ResourceConnection;

class Journal
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function find(string $target, string $sku): ?array
    {
        $db = $this->resource->getConnection();
        $item = $db->fetchRow($db->select()->from($this->table())
            ->where('fingerprint = ?', $target)->where('sku_hash = ?', hash('sha256', $sku)));
        if (!$item) {
            return null;
        }
        if ($item['sku'] !== $sku || !hash_equals($item['plan_hash'], hash('sha256', $item['payload']))) {
            throw new Failure('listing_record_mismatch');
        }
        foreach (['history', 'receipt'] as $key) {
            $item[$key] = json_decode($item[$key], true, 32, JSON_THROW_ON_ERROR);
        }
        return $item;
    }

    public function record(
        array $binding,
        ?array $prior,
        string $action,
        string $state,
        string $code,
        array $receipt,
        int $delay = 0
    ): array {
        if (!in_array($state, ['submitting', 'action_required', 'pending', 'rejected', 'unconfirmed', 'conflict', 'active'], true)
            || !preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $code)) {
            throw new Failure('invalid_listing_transition');
        }
        Options::validate($receipt);
        $encoded = Options::json($receipt);
        if (strlen($encoded) > 65535) {
            throw new Failure('invalid_listing_receipt');
        }
        $now = gmdate('Y-m-d H:i:s');
        $history = $prior['history'] ?? [];
        $history[] = ['at' => $now, 'run_id' => (int)$binding['run_id'], 'action' => $action, 'state' => $state, 'code' => $code];
        $polls = $action === 'observe' ? (int)($prior['polls'] ?? 0) + 1 : 0;
        $next = null;
        if (in_array($state, ['submitting', 'pending', 'unconfirmed'], true) && $polls < 16) {
            $next = gmdate('Y-m-d H:i:s', time() + max(60, min(86400, $delay), min(3600, 60 * (2 ** min(6, $polls)))));
        }
        $record = array_intersect_key($binding, array_flip(['fingerprint', 'profile_id', 'run_id', 'sku', 'plan_hash', 'payload']));
        $record += [
            'sku_hash' => hash('sha256', $binding['sku']), 'sequence' => (int)($prior['sequence'] ?? 0) + 1,
            'state' => $state, 'code' => $code, 'history' => Options::json(array_slice($history, -25)), 'receipt' => $encoded,
            'polls' => $polls, 'next_check' => $next, 'updated_at' => $now,
        ];
        $db = $this->resource->getConnection();
        if ($prior) {
            $updated = $db->update($this->table(), $record, [
                'fingerprint = ?' => $prior['fingerprint'], 'sku_hash = ?' => $prior['sku_hash'],
                'sequence = ?' => $prior['sequence'], 'profile_id = ?' => $prior['profile_id'],
            ]);
            if ($updated !== 1) {
                throw new Failure('listing_changed');
            }
        } else {
            $db->insert($this->table(), $record);
        }
        $record['history'] = array_slice($history, -25);
        $record['receipt'] = $receipt;
        return $record;
    }

    public function active(int $profile, string $target, int $store, array $skus): array
    {
        $db = $this->resource->getConnection();
        $hashes = array_map(static fn(string $sku): string => hash('sha256', $sku), $skus);
        $query = $db->select()->from($this->table(), [
            'sku', 'offer_id' => new \Zend_Db_Expr("JSON_UNQUOTE(JSON_EXTRACT(receipt, '$.offer_id'))"),
        ])->where('fingerprint = ?', $target)->where('sku_hash IN (?)', $hashes)
            ->where('profile_id = ?', $profile)->where('state = ?', 'active')
            ->where("JSON_EXTRACT(payload, '$.store') = ?", $store);
        $ids = [];
        foreach ($db->fetchAll($query) as $row) {
            // Amazon and Walmart address the listing directly by the seller SKU.
            $ids[$row['sku']] = (string)($row['offer_id'] ?? '');
        }
        return $ids;
    }

    public function recent(int $id, string $target, bool $due = false): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->table(), ['sku', 'state', 'code', 'run_id', 'updated_at', 'next_check'])
            ->where('profile_id = ?', $id)->where('fingerprint = ?', $target);
        if ($due) {
            $query->where('next_check <= ?', gmdate('Y-m-d H:i:s'))->order('next_check ASC')->limit(5);
        } else {
            $query->order('updated_at DESC')->limit(25);
        }
        return $db->fetchAll($query);
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_feed_listing');
    }
}
