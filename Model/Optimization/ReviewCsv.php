<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Optimization;

use KramKit\ProductFeed\Model\Channel\Writer;
use Magento\Framework\Exception\LocalizedException;

class ReviewCsv
{
    private const COLUMNS = ['sku', 'state', 'old_title', 'old_description', 'title', 'description'];

    public function __construct(private readonly Store $jobs)
    {
    }

    public function export(int $job, string $path): int
    {
        if ($path === '' || str_contains($path, '://') || preg_match('/[\x00-\x1f\x7f]/', $path)
            || str_ends_with($path, DIRECTORY_SEPARATOR) || realpath(dirname($path)) === false) {
            throw new LocalizedException(__('Choose a new, writable local path for the review CSV.'));
        }
        $mask = umask(0077);
        try {
            $stream = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($stream === false) {
            throw new LocalizedException(__('Could not create the private review CSV at the selected path.'));
        }
        $complete = false;
        try {
            $this->line($stream, self::COLUMNS);
            $after = 0;
            $count = 0;
            while ($rows = $this->jobs->page($job, $after)) {
                foreach ($rows as $row) {
                    $this->line($stream, array_map(static fn(string $key): string => $row[$key], self::COLUMNS));
                    $after = (int)$row['id'];
                    ++$count;
                }
            }
            $complete = fflush($stream);
        } finally {
            $closed = fclose($stream);
            if (!$complete || !$closed) {
                unlink($path);
            }
        }
        if (!$complete || !$closed) {
            throw new LocalizedException(__('The complete review CSV could not be written.'));
        }
        return $count;
    }

    private function line($stream, array $values): void
    {
        $line = Writer::delimited($values, ',');
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new LocalizedException(__('The complete review CSV could not be written.'));
        }
    }
}
