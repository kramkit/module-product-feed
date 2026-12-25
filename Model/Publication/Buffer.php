<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Publication;

use Magento\Framework\Exception\LocalizedException;
use PDO;
use PDOStatement;

/**
 * Disposable per-run database. Only completed extraction batches survive a process interruption.
 * Rebuilding the output from the start also rebuilds the duplicate and comparison indexes.
 */
final class Buffer
{
    private PDO $db;
    private PDOStatement $lookup;
    private PDOStatement $insert;

    public function __construct(string $path)
    {
        if (!is_file($path)) {
            $file = fopen($path, 'xb');
            if (!$file || !chmod($path, 0600)) {
                throw new LocalizedException(__('Could not start a private feed checkpoint.'));
            }
            fclose($file);
        }
        $this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA cache_size=-8192; PRAGMA temp_store=FILE; PRAGMA synchronous=FULL;
            CREATE TABLE IF NOT EXISTS batch (id INTEGER PRIMARY KEY, data BLOB NOT NULL);
            CREATE TABLE IF NOT EXISTS marker (complete INTEGER NOT NULL);
            CREATE TEMP TABLE identifiers (code BLOB PRIMARY KEY, entity INTEGER NOT NULL) WITHOUT ROWID;
            CREATE TEMP TABLE previous (sku TEXT PRIMARY KEY, price TEXT, stock TEXT, digest TEXT) WITHOUT ROWID');
        $this->lookup = $this->db->prepare('SELECT entity FROM identifiers WHERE code = ?');
        $this->insert = $this->db->prepare('INSERT INTO identifiers VALUES (?, ?)');
    }

    public function cursor(): int
    {
        return (int)$this->db->query('SELECT MAX(id) FROM batch')->fetchColumn();
    }

    public function extract(callable $read): void
    {
        if ($this->db->query('SELECT 1 FROM marker')->fetchColumn()) {
            return;
        }
        $after = $this->cursor();
        $insert = $this->db->prepare('INSERT INTO batch VALUES (?, ?)');
        $this->db->beginTransaction();
        try {
            $count = 0;
            foreach ($read($after) as $row) {
                if ($row['entity_id'] <= $after) {
                    throw new LocalizedException(__('Catalog order changed during extraction.'));
                }
                $after = $row['entity_id'];
                $insert->execute([$after, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                if (++$count % 1000 === 0) {
                    $this->db->commit();
                    $this->db->beginTransaction();
                }
            }
            $this->db->exec('INSERT INTO marker VALUES (1)');
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function rows(): \Generator
    {
        foreach ($this->db->query('SELECT data FROM batch ORDER BY id') as $row) {
            yield json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR);
        }
    }

    public function first(string $code): int
    {
        $this->lookup->execute([$code]);
        return (int)$this->lookup->fetchColumn();
    }

    public function claim(string $code, int $id): void
    {
        $this->insert->execute([$code, $id]);
    }

    public function database(): PDO
    {
        return $this->db;
    }
}
