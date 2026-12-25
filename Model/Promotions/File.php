<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Promotions;

use KramKit\ProductFeed\Model\Channel\Fields;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;

class File
{
    private const COLUMNS = [
        'promotion_id', 'product_applicability', 'offer_type', 'long_title', 'promotion_effective_dates',
        'redemption_channel', 'promotion_destination', 'generic_redemption_code', 'coupon_value_type',
        'percent_off', 'money_off_amount', 'minimum_purchase_amount',
    ];

    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public function write(string $path, array $rows): void
    {
        $path = $this->destination($path);
        if (!$rows) {
            throw new LocalizedException(__('Select at least one eligible promotion.'));
        }
        $lines = [implode("\t", self::COLUMNS)];
        foreach ($rows as $row) {
            $cells = [];
            foreach (self::COLUMNS as $column) {
                $value = $row[$column] ?? null;
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $value)
                    || Fields::isSpreadsheetFormula($value)) {
                    throw new LocalizedException(__('The reviewed promotion contains an unsafe text field.'));
                }
                $cells[] = $value;
            }
            $lines[] = implode("\t", $cells);
        }
        $content = implode("\n", $lines) . "\n";
        $previousMask = umask(0077);
        try {
            $stream = @fopen($path, 'xb');
        } finally {
            umask($previousMask);
        }
        if ($stream === false) {
            throw new LocalizedException(__('Could not create the new private promotions file.'));
        }
        $done = false;
        try {
            $done = fwrite($stream, $content) === strlen($content) && fflush($stream);
        } finally {
            $closed = fclose($stream);
            if (!$done || !$closed) {
                unlink($path);
            }
        }
        if (!$done || !$closed) {
            throw new LocalizedException(__('The complete promotions file could not be written.'));
        }
    }

    private function destination(string $path): string
    {
        if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) || str_contains($path, '://')
            || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['tsv', 'txt'], true)) {
            throw new LocalizedException(__('Choose a new private local .tsv or .txt file.'));
        }
        $directory = realpath(dirname($path));
        $root = realpath($this->directories->getRoot());
        $public = realpath($this->directories->getPath(DirectoryList::PUB));
        $var = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        if ($directory === false || !is_dir($directory) || !is_writable($directory) || $this->within($directory, $public)
            || ($this->within($directory, $root) && !$this->within($directory, $var))) {
            throw new LocalizedException(__('Choose a private directory under Magento var or outside the Magento installation.'));
        }
        return $directory . DIRECTORY_SEPARATOR . basename($path);
    }

    private function within(string $path, string|false $directory): bool
    {
        return $directory !== false && ($path === $directory || str_starts_with($path, rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR));
    }
}
