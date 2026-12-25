<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Zend_Db_Expr;

class Ledger
{
    private const CLICK = 'kramkit_feed_attribution_click';
    private const DAY = 'kramkit_feed_attribution_day';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function enabledProfiles(int $store, array $profiles): array
    {
        if (!$profiles) {
            return [];
        }
        $db = $this->db();
        return array_map('intval', $db->fetchCol(
            $db->select()->from($this->table('kramkit_feed_profile'), ['id'])
                ->where('id IN (?)', $profiles)
                ->where('published_id IS NOT NULL')
                ->where("JSON_UNQUOTE(JSON_EXTRACT(definition, '$.store_id')) = ?", (string)$store)
                ->where("JSON_UNQUOTE(JSON_EXTRACT(definition, '$.attribution_enabled')) IN ('1', 'true')")
        ));
    }

    public function record(int $profile, int $store, int $product, string $visitor, int $now): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            try {
                $db->insert($this->table(self::CLICK), [
                    'profile_id' => $profile, 'store_id' => $store, 'product_id' => $product,
                    'visitor_hash' => hash('sha256', $visitor),
                    'bucket' => intdiv($now, 1800), 'clicked_at' => gmdate('Y-m-d H:i:s', $now),
                ]);
            } catch (DuplicateException) {
                $db->commit();
                return;
            }
            $db->insertOnDuplicate(
                $this->table(self::DAY),
                ['profile_id' => $profile, 'store_id' => $store, 'click_day' => gmdate('Y-m-d', $now), 'clicks' => 1],
                ['clicks' => new Zend_Db_Expr('clicks + 1')]
            );
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function latest(int $store, array $products, string $visitor, int $now): ?array
    {
        if (!$products) {
            return null;
        }
        $db = $this->db();
        $clicks = $this->table(self::CLICK);
        $query = $db->select()->from(['c' => $clicks], ['profile_id', 'product_id', 'clicked_at'])
            ->joinInner(['p' => $this->table('kramkit_feed_profile')], 'c.profile_id = p.id', [])
            ->where('c.visitor_hash = ?', hash('sha256', $visitor))
            ->where('c.store_id = ?', $store)
            ->where('c.product_id IN (?)', $products)
            ->where('c.clicked_at >= ?', gmdate('Y-m-d H:i:s', $now - Config::WINDOW))
            ->where('c.clicked_at <= ?', gmdate('Y-m-d H:i:s', $now))
            ->where('p.published_id IS NOT NULL')
            ->where("JSON_UNQUOTE(JSON_EXTRACT(p.definition, '$.store_id')) = ?", (string)$store)
            ->where("JSON_UNQUOTE(JSON_EXTRACT(p.definition, '$.attribution_enabled')) IN ('1', 'true')")
            ->order(['c.clicked_at DESC', 'c.id DESC'])->limit(1);
        return $db->fetchRow($query) ?: null;
    }

    public function forget(int $store, string $visitor): void
    {
        $this->db()->delete($this->table(self::CLICK), [
            'store_id = ?' => $store, 'visitor_hash = ?' => hash('sha256', $visitor),
        ]);
    }

    public function prune(): void
    {
        $this->db()->delete(
            $this->table(self::CLICK),
            ['clicked_at < ?' => gmdate('Y-m-d H:i:s', time() - Config::WINDOW)]
        );
    }

    public function clicks(int $profile, int $store, string $from, string $to): int
    {
        $db = $this->db();
        return (int)$db->fetchOne(
            $db->select()->from($this->table(self::DAY), new Zend_Db_Expr('SUM(clicks)'))
                ->where('profile_id = ?', $profile)->where('store_id = ?', $store)
                ->where('click_day >= ?', $from)->where('click_day <= ?', $to)
        );
    }

    /** Yield attributed orders and their matching merchandise lines without loading customer data. */
    public function sales(int $profile, int $store, string $from, string $until): iterable
    {
        $db = $this->resource->getConnection('sales');
        $itemTable = $this->table('sales_order_item');
        $after = 0;
        do {
            $orders = $db->fetchAll(
                $db->select()->from($this->table('sales_order'), [
                    'entity_id', 'product_id' => 'kramkit_feed_product_id', 'base_currency_code',
                ])
                    ->where('kramkit_feed_profile_id = ?', $profile)->where('store_id = ?', $store)
                    ->where('kramkit_feed_click_at >= ?', $from)->where('kramkit_feed_click_at < ?', $until)
                    ->where('state <> ?', 'canceled')->where('entity_id > ?', $after)
                    ->order('entity_id ASC')->limit(250)
            );
            if (!$orders) {
                break;
            }
            $after = (int)end($orders)['entity_id'];
            $lines = $db->fetchAll(
                $db->select()->from(['i' => $itemTable], ['order_id', 'product_id', 'base_cost'])
                    ->joinLeft(['p' => $itemTable], 'i.parent_item_id = p.item_id AND i.order_id = p.order_id', [])
                    ->columns(array_combine(
                        Line::FIELDS,
                        array_map(static fn(string $field): Zend_Db_Expr => new Zend_Db_Expr(
                            "IF(i.parent_item_id IS NULL, i.{$field}, p.{$field})"
                        ), Line::FIELDS)
                    ))
                    ->where('i.order_id IN (?)', array_column($orders, 'entity_id'))
                    ->where('i.product_type IN (?)', Line::TYPES)
                    ->where('(i.parent_item_id IS NULL OR p.product_type = ?)', 'configurable')
            );
            $byOrder = [];
            foreach ($lines as $line) {
                $byOrder[(int)$line['order_id']][(int)$line['product_id']][] = $line;
            }
            foreach ($orders as $order) {
                yield [
                    'currency' => $order['base_currency_code'],
                    'lines' => $byOrder[(int)$order['entity_id']][(int)$order['product_id']] ?? [],
                ];
            }
        } while (count($orders) === 250);
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
