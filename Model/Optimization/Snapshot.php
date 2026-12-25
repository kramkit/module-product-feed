<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Optimization;

use KramKit\ProductFeed\Model\Artifacts;

/** Seal a Pilot-verified stream once and authenticate just the bytes used in each worker batch. */
class Snapshot
{
    private const BLOCK_BYTES = 1048576;
    private const DIGEST_BYTES = 32;
    private const MAX_RECORD_BYTES = 4194304;
    private const MAX_PAGE_BYTES = 1048576;
    private const MAX_INDEX_BYTES = 10 * 1024 * 1024;
    private const COPY_FIELDS = [
        'id' => true, 'gtin' => true, 'mpn' => true, 'item_group_id' => true, 'title' => true,
        'brand' => true, 'color' => true, 'size' => true, 'material' => true, 'description' => true,
    ];

    public function __construct(private readonly Artifacts $artifacts)
    {
    }

    public function intact(array $run): bool
    {
        return $this->artifacts->intact($run);
    }

    public function seal(int $runId, string $expectedHash): array
    {
        $stream = $this->open($runId);
        $fileHash = hash_init('sha256');
        $index = '';
        $size = 0;
        try {
            while (!feof($stream)) {
                $block = fread($stream, self::BLOCK_BYTES);
                if ($block === false || ($block === '' && !feof($stream))) {
                    throw new StaleSnapshot();
                }
                if ($block === '') {
                    break;
                }
                if (strlen($block) < self::BLOCK_BYTES && !feof($stream)) {
                    throw new StaleSnapshot();
                }
                $size += strlen($block);
                $index .= hash('sha256', $block, true);
                hash_update($fileHash, $block);
                if (strlen($index) > self::MAX_INDEX_BYTES) {
                    throw new StaleSnapshot();
                }
            }
            if ($size === 0 || !hash_equals($expectedHash, hash_final($fileHash))) {
                throw new StaleSnapshot();
            }
            return ['bytes' => $size, 'digests' => base64_encode($index)];
        } finally {
            fclose($stream);
        }
    }

    public function page(array $job, int $limit): array
    {
        $start = (int)$job['cursor'];
        $size = $job['checkpoint']['bytes'];
        $digests = base64_decode($job['checkpoint']['digests'], true);
        if ($start < 0 || $start >= $size || $digests === false) {
            throw new StaleSnapshot();
        }
        $stream = $this->open((int)$job['run_id']);
        try {
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] !== $size || fseek($stream, $start) !== 0) {
                throw new StaleSnapshot();
            }
            $end = $start;
            $records = [];
            $pageHash = hash_init('sha256');
            while (count($records) < $limit && $end < $size && $end - $start < self::MAX_PAGE_BYTES) {
                $line = fgets($stream, self::MAX_RECORD_BYTES + 1);
                if ($line === false || !str_ends_with($line, "\n")) {
                    throw new StaleSnapshot();
                }
                hash_update($pageHash, $line);
                $end += strlen($line);
                $records[] = $line;
            }
            if (!$records || $end > $size || !$this->matches($stream, $digests, $start, $end, $size, hash_final($pageHash))) {
                throw new StaleSnapshot();
            }
            $rows = [];
            foreach ($records as $line) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                $rows[] = array_intersect_key($row, self::COPY_FIELDS);
            }
            return ['cursor' => $end, 'rows' => $rows];
        } finally {
            fclose($stream);
        }
    }

    private function matches($stream, string $digests, int $start, int $end, int $size, string $expected): bool
    {
        $index = intdiv($start, self::BLOCK_BYTES);
        $offset = $index * self::BLOCK_BYTES;
        if (fseek($stream, $offset) !== 0) {
            return false;
        }
        $actual = hash_init('sha256');
        while ($offset < $end) {
            $length = min(self::BLOCK_BYTES, $size - $offset);
            $block = fread($stream, $length);
            $digest = substr($digests, $index * self::DIGEST_BYTES, self::DIGEST_BYTES);
            if ($block === false || strlen($block) !== $length || !hash_equals($digest, hash('sha256', $block, true))) {
                return false;
            }
            $sliceStart = max(0, $start - $offset);
            hash_update($actual, substr($block, $sliceStart, min($length, $end - $offset) - $sliceStart));
            $offset += $length;
            ++$index;
        }
        return hash_equals($expected, hash_final($actual));
    }

    private function open(int $runId)
    {
        $stream = @fopen($this->artifacts->path($runId, 'offers.jsonl'), 'rb');
        if ($stream === false) {
            throw new StaleSnapshot();
        }
        return $stream;
    }
}
