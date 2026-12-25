<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Remote\Service;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PDO;

class Priorities
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly Profiles $profiles,
        private readonly Artifacts $files,
        private readonly Service $remote
    ) {
    }

    public function report(int $id, string $connection = ''): array
    {
        $profile = $this->profiles->get($id);
        $store = (int)$profile['definition']['store_id'];
        /** @var \Magento\Store\Model\Store $view */
        $view = $this->stores->getStore($store);
        $currency = (string)$view->getBaseCurrencyCode();
        $run = null;
        foreach ($this->profiles->history($id) as $candidate) {
            if ($candidate['mode'] !== 'refresh' && isset($candidate['summary']['counts']) && $candidate['revision'] == $profile['revision']) {
                $run = $candidate;
                break;
            }
        }
        if (!$run) {
            throw new LocalizedException(__('Run a full audit of the current revision first.'));
        }
        $start = gmdate('Y-m-d', time() - 30 * 86400);
        $end = gmdate('Y-m-d', time() - 86400);
        $insights = $connection === '' ? [] : $this->remote->insights($id, $connection, $start, $end);
        $file = fopen($this->files->download($run, 'report'), 'rb');
        try {
            $result = self::rank($file, $this->sales($store, $currency, $start), $insights['rows'] ?? []);
        } finally {
            fclose($file);
        }
        return [
            'run_id' => (int)$run['id'], 'store_id' => $store, 'currency' => $currency,
            'from' => $start, 'to' => $end, 'click_scope' => $insights['scope'] ?? null,
            'truncated' => $insights['truncated'] ?? false, 'items' => $result,
        ];
    }

    /** @param resource $file */
    public static function rank($file, iterable $sales, array $clicks): array
    {
        // SQLite manages a private temporary file and removes it when the connection closes.
        $db = new PDO('sqlite:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE issues (entity INTEGER PRIMARY KEY, sku TEXT, severity INTEGER, code TEXT, message TEXT,
            revenue REAL DEFAULT 0, clicks INTEGER DEFAULT 0); CREATE INDEX sku_idx ON issues (sku)');
        $db->beginTransaction();
        $put = $db->prepare('INSERT INTO issues(entity, sku, severity, code, message) VALUES (?,?,?,?,?)
            ON CONFLICT(entity) DO UPDATE SET severity=excluded.severity, code=excluded.code, message=excluded.message
            WHERE excluded.severity > severity');
        fgetcsv($file, escape: '');
        while (($row = fgetcsv($file, escape: '')) !== false) {
            if (count($row) !== 7 || $row[3] === 'info') {
                continue;
            }
            $sku = $row[1];
            if (str_starts_with($sku, "'") && Fields::isSpreadsheetFormula(substr($sku, 1))) {
                $sku = substr($sku, 1);
            }
            $put->execute([(int)$row[0], $sku, $row[3] === 'error' ? 2 : 1, $row[4], $row[6]]);
        }
        $update = $db->prepare('UPDATE issues SET revenue = revenue + ? WHERE sku = ?');
        foreach ($sales as $sale) {
            $update->execute([(float)$sale['revenue'], $sale['sku']]);
        }
        $update = $db->prepare('UPDATE issues SET clicks = clicks + ? WHERE sku = ?');
        foreach ($clicks as $item) {
            $update->execute([(int)$item['clicks'], $item['sku']]);
        }
        $db->commit();
        return $db->query("SELECT entity, sku, CASE severity WHEN 2 THEN 'error' ELSE 'warning' END AS level,
            code, message, round(revenue, 2) AS sales, clicks FROM issues
            ORDER BY severity DESC, revenue DESC, clicks DESC, entity LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function sales(int $store, string $currency, string $start): \Generator
    {
        $db = $this->resource->getConnection('sales');
        $orders = $this->resource->getTableName('sales_order', 'sales');
        $items = $this->resource->getTableName('sales_order_item', 'sales');
        $sku = 'COALESCE(child.sku, i.sku)';
        $amount = 'COALESCE(i.base_row_invoiced,0) - COALESCE(i.base_discount_invoiced,0)'
            . ' - COALESCE(i.base_amount_refunded,0) + COALESCE(i.base_discount_refunded,0)';
        $query = $db->select()->from(['o' => $orders], [])
            ->join(['i' => $items], 'i.order_id = o.entity_id AND i.parent_item_id IS NULL', [])
            ->joinLeft(['child' => $items], "i.product_type = 'configurable' AND child.parent_item_id = i.item_id", [])
            ->columns(['sku' => new \Zend_Db_Expr($sku), 'revenue' => new \Zend_Db_Expr("SUM($amount)")])
            ->where('o.store_id = ?', $store)->where('o.base_currency_code = ?', $currency)
            ->where('o.created_at >= ?', $start)->where('o.created_at < ?', gmdate('Y-m-d'))
            ->where('o.state <> ?', 'canceled')->group(new \Zend_Db_Expr($sku));
        $result = $db->query($query);
        while ($row = $result->fetch()) {
            yield $row;
        }
    }
}
