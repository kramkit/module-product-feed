<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Publication;

use KramKit\ProductFeed\Model\Artifacts;
use Magento\Framework\Exception\LocalizedException;
use PDO;
use PDOStatement;

final class Comparison
{
    private PDOStatement $lookup;
    private PDOStatement $remove;
    private int $previous = 0;
    private bool $hasRows = false;
    private int $compared = 0;
    private array $changes = [
        'added' => 0, 'removed' => 0, 'updated' => 0, 'unchanged' => 0,
        'price' => 0, 'large_price' => 0, 'stock' => 0, 'currency' => 0,
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly Artifacts $files,
        private readonly mixed $output,
        private readonly array $definition,
        ?array $published
    ) {
        $this->files->csv($output, ['sku', 'change', 'previous_price', 'price', 'previous_stock', 'stock']);
        $this->lookup = $db->prepare('SELECT * FROM previous WHERE sku = ?');
        $this->remove = $db->prepare('DELETE FROM previous WHERE sku = ?');
        if ($published === null) {
            return;
        }
        $this->previous = (int)$published['summary']['counts']['eligible'];
        if (!isset($published['summary']['offers_hash'])) {
            return; // A version 1 snapshot supports a count comparison only.
        }
        $path = $files->path((int)$published['id'], 'offers.jsonl');
        if (!is_file($path) || !hash_equals($published['summary']['offers_hash'], hash_file('sha256', $path))) {
            throw new LocalizedException(__('The approved comparison file is damaged. Restore a verified run first.'));
        }
        $file = fopen($path, 'rb');
        $insert = $db->prepare('INSERT INTO previous VALUES (?, ?, ?, ?)');
        $count = 0;
        try {
            $db->beginTransaction();
            while (($line = fgets($file)) !== false) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                $insert->execute([$row['id'], self::price($row), $this->stock($row), hash('sha256', $line)]);
                ++$count;
            }
            $db->commit();
        } finally {
            fclose($file);
        }
        if ($count !== $this->previous) {
            throw new LocalizedException(__('The approved offer count does not match the comparison file.'));
        }
        $this->hasRows = true;
    }

    public function observe(array $row, string $line): void
    {
        if (!$this->hasRows) {
            return;
        }
        $sku = $row['id'];
        $price = self::price($row);
        $this->lookup->execute([$sku]);
        $old = $this->lookup->fetch(PDO::FETCH_ASSOC);
        $this->lookup->closeCursor();
        if (!$old) {
            ++$this->changes['added'];
            $this->files->csv($this->output, [$sku, 'added', '', $price, '', $this->stock($row)]);
            return;
        }
        ++$this->compared;
        $this->remove->execute([$sku]);
        if ($old['digest'] === hash('sha256', $line)) {
            ++$this->changes['unchanged'];
            return;
        }
        ++$this->changes['updated'];
        $fields = [];
        if ($old['price'] !== $price) {
            ++$this->changes['price'];
            $fields[] = 'price';
            if ($price === '' || $old['price'] === '') {
                ++$this->changes['large_price'];
            } elseif (substr($price, -3) !== substr($old['price'], -3)) {
                ++$this->changes['currency'];
                $fields[] = 'currency';
            } elseif (
                abs((float)$price - (float)$old['price']) * 100 >=
                $this->definition['price_delta'] * (float)$old['price']
            ) {
                ++$this->changes['large_price'];
            }
        }
        if ($old['stock'] !== $this->stock($row)) {
            $fields[] = 'stock';
            ++$this->changes['stock'];
        }
        $this->files->csv($this->output, [
            $sku, implode('+', $fields) ?: 'attributes', $old['price'], $price, $old['stock'], $this->stock($row),
        ]);
    }

    private function stock(array $row): string
    {
        $stock = $row['availability'] ?? '';
        return (str_ends_with($this->definition['channel'] ?? '', '_sync')
            || str_ends_with($this->definition['channel'] ?? '', '_listing')) && isset($row['quantity'])
            ? $stock . '/' . $row['quantity'] : $stock;
    }

    public function finish(array $summary, bool $strict): array
    {
        $eligible = $summary['counts']['eligible'];
        if ($this->hasRows) {
            foreach ($this->db->query('SELECT * FROM previous ORDER BY sku') as $row) {
                ++$this->changes['removed'];
                $this->files->csv($this->output, [$row['sku'], 'removed', $row['price'], '', $row['stock'], '']);
            }
        } else {
            $this->changes['removed'] = max(0, $this->previous - $eligible);
            $this->changes['added'] = max(0, $eligible - $this->previous);
        }
        $summary['comparison'] = $this->changes + [
            'previous' => $this->previous, 'compared' => $this->compared, 'exact' => $this->hasRows,
        ];
        $blocks = array_filter([$summary['reason']]);
        if ($strict && $summary['counts']['errors']) {
            $blocks[] = (string)__('Strict publication requires zero audit errors.');
        }
        if ($eligible < $this->definition['min_offers']) {
            $blocks[] = (string)__('The feed is below the minimum number of offers.');
        }
        if ($this->changes['currency']) {
            $blocks[] = (string)__('The currency changed for existing offers. Start a separate profile for a new currency.');
        }
        foreach (['removed' => 'max_removed', 'large_price' => 'max_price_changes', 'stock' => 'max_stock_changes'] as $key => $limit) {
            $base = $key === 'removed' ? $this->previous : $this->compared;
            if ($base && $this->changes[$key] * 100 > $base * $this->definition[$limit]) {
                $blocks[] = (string)__('Review %1. %2 of %3 offers exceed the %4% limit.',
                    $key, $this->changes[$key], $base, $this->definition[$limit]);
            }
        }
        $summary['reason'] = implode(' ', $blocks);
        return $summary;
    }

    private static function price(array $row): string
    {
        return ($row['sale_price'] ?? '') ?: ($row['price'] ?? '');
    }
}
