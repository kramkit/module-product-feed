<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;

/** Immutable run files are referenced by the database only after both streams have closed. */
class Artifacts
{
    private const TYPES = [
        'report.csv', 'changes.csv', 'feed.xml', 'feed.csv', 'feed.tsv', 'feed.json', 'feed.jsonl',
        'offers.jsonl', 'buffer.db', 'buffer.db-journal',
    ];

    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public function create(int $run, string $type)
    {
        $path = $this->path($run, $type);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new LocalizedException(__('Cannot create the private feed directory.'));
        }
        $stream = fopen($path, 'xb');
        if (!$stream || !chmod($path, 0600)) {
            throw new LocalizedException(__('Cannot create a private feed file.'));
        }
        return $stream;
    }

    public function report($stream, array $item): void
    {
        foreach ($item['issues'] as $issue) {
            $this->csv($stream, [
                $item['entity_id'], $item['sku'], $item['status'], $issue['severity'],
                $issue['code'], $issue['field'], $issue['message'],
            ]);
        }
    }

    public function csv($stream, array $columns): void
    {
        $values = array_map(static function ($value): string {
            $value = (string)$value;
            return Channel\Fields::isSpreadsheetFormula($value) ? "'" . $value : $value;
        }, $columns);
        $cells = array_map(static fn($value) => str_replace('"', '""', $value), $values);
        $line = '"' . implode('","', $cells) . "\"\r\n";
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new LocalizedException(__('Cannot write the issue report.'));
        }
    }

    public function path(int $run, string $type): string
    {
        if ($run < 1 || !in_array($type, self::TYPES, true)) {
            throw new LocalizedException(__('Unknown feed artifact.'));
        }
        return $this->directories->getPath(DirectoryList::VAR_DIR) . '/kramkit_product_feed/' . $run . '-' . $type;
    }

    public function clearBuffer(int $run): void
    {
        foreach (['buffer.db', 'buffer.db-journal'] as $type) {
            $path = $this->path($run, $type);
            if (is_file($path) && !unlink($path)) {
                throw new LocalizedException(__('Cannot clear the completed checkpoint.'));
            }
        }
    }

    public function remove(int $run, bool $keepReport = false, bool $keepBuffer = false): void
    {
        foreach (self::TYPES as $type) {
            if (($keepReport && in_array($type, ['report.csv', 'changes.csv'], true))
                || ($keepBuffer && str_starts_with($type, 'buffer.'))) {
                continue;
            }
            $path = $this->path($run, $type);
            if (is_file($path) && !unlink($path)) {
                throw new LocalizedException(__('Cannot remove the previous feed file.'));
            }
        }
    }

    public function intact(array $run, bool $allowReview = false): bool
    {
        if (($run['status'] !== 'published' && !($allowReview && $run['status'] === 'review')) || !isset($run['summary']['feed_hash'], $run['summary']['offers_hash'])) {
            return false;
        }
        foreach (['feed.' . $run['summary']['format'] => 'feed_hash', 'offers.jsonl' => 'offers_hash'] as $type => $key) {
            $path = $this->path((int)$run['id'], $type);
            if (!is_readable($path) || !hash_equals($run['summary'][$key], hash_file('sha256', $path))) {
                return false;
            }
        }
        return true;
    }

    public function download(array $run, string $kind): string
    {
        $allowed = match ($kind) {
            'feed' => in_array($run['status'], ['published', 'review'], true),
            'report', 'changes' => in_array($run['status'], ['published', 'blocked', 'audited', 'review', 'declined', 'unchanged'], true),
            default => false,
        };
        if (!$allowed) {
            throw new LocalizedException(__('The requested download is unavailable.'));
        }
        $type = $kind === 'feed' ? 'feed.' . $run['summary']['format'] : $kind . '.csv';
        $path = $this->path((int)$run['id'], $type);
        if (!is_readable($path) || ($kind === 'feed' && isset($run['summary']['feed_hash'])
            && !hash_equals($run['summary']['feed_hash'], hash_file('sha256', $path)))) {
            throw new LocalizedException(__('This file has expired or is unavailable.'));
        }
        return $path;
    }
}
