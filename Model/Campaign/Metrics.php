<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Campaign;

use Magento\Framework\Exception\LocalizedException;

final class Metrics
{
    private const OPTIONAL = ['impressions', 'clicks', 'revenue', 'spend', 'currency'];
    private const FILE_LIMIT = 33554432;
    private const LINE_LIMIT = 4096;
    private const ROW_LIMIT = 100000;

    public static function csv(string $path): array
    {
        $file = $path !== '' && !str_contains($path, "\0") ? realpath($path) : false;
        $size = $file !== false && is_file($file) ? @filesize($file) : false;
        if ($size === false || $size > self::FILE_LIMIT || !($stream = @fopen($file, 'rb'))) {
            throw new LocalizedException(__('Open a regular local CSV file no larger than 32 MB.'));
        }

        return self::parse($stream);
    }

    public static function pasted(string $csv): array
    {
        if (strlen($csv) > 2097152) {
            throw new LocalizedException(__('Paste up to 2 MiB of aggregate campaign data or use the CLI for a larger file.'));
        }
        $stream = fopen('php://memory', 'w+b');
        if (fwrite($stream, $csv) !== strlen($csv)) {
            fclose($stream);
            throw new LocalizedException(__('Could not read campaign data.'));
        }
        rewind($stream);
        return self::parse($stream);
    }

    /** @param resource $stream */
    private static function parse($stream): array
    {
        try {
            $header = self::line($stream);
            if ($header !== null && str_starts_with($header, "\xEF\xBB\xBF")) {
                $header = substr($header, 3);
            }
            $columns = $header === null ? [] : str_getcsv($header, escape: '');
            if (
                !in_array('sku', $columns, true) || count($columns) < 2
                || count($columns) !== count(array_unique($columns))
                || array_diff($columns, ['sku', ...self::OPTIONAL])
                || array_diff($columns, ['sku', 'currency']) === []
            ) {
                throw new LocalizedException(__('Use a SKU column named sku and supported aggregate metric columns.'));
            }
            $rows = [];
            $number = 1;
            while (($line = self::line($stream)) !== null) {
                ++$number;
                if ($line === '') {
                    continue;
                }
                if (count($rows) >= self::ROW_LIMIT) {
                    throw new LocalizedException(__('Limit the metrics CSV to 100,000 SKUs.'));
                }
                $values = str_getcsv($line, escape: '');
                if (count($values) !== count($columns)) {
                    throw new LocalizedException(__('Unexpected number of columns on metrics CSV row %1.', $number));
                }
                $data = array_combine($columns, $values);
                $sku = $data['sku'];
                $currency = $data['currency'] ?? '';
                if (
                    $sku === '' || strlen($sku) > 2048 || preg_match('/\A\s|\s\z|\p{C}/u', $sku)
                    || isset($rows[$sku]) || ($currency !== '' && !preg_match('/^[A-Z]{3}$/D', $currency))
                ) {
                    throw new LocalizedException(__('Check SKU uniqueness, SKU and currency on CSV row %1.', $number));
                }
                $impressions = self::value($data['impressions'] ?? '', '/^\d{1,12}$/D', $number);
                $clicks = self::value($data['clicks'] ?? '', '/^\d{1,12}$/D', $number);
                $revenue = self::value($data['revenue'] ?? '', '/^-?\d{1,12}(?:\.\d{1,6})?$/D', $number);
                $spend = self::value($data['spend'] ?? '', '/^\d{1,12}(?:\.\d{1,6})?$/D', $number);
                if ($currency === '' && ($revenue !== null || $spend !== null)) {
                    throw new LocalizedException(__('Provide a currency for revenue or spend on CSV row %1.', $number));
                }
                $rows[$sku] = compact('impressions', 'clicks', 'revenue', 'spend', 'currency');
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public static function google(array $report): array
    {
        $rows = [];
        foreach ($report['rows'] as $row) {
            $sku = $row['sku'];
            $rows[$sku] ??= ['impressions' => 0, 'clicks' => 0, 'revenue' => null, 'spend' => null, 'currency' => ''];
            $rows[$sku]['impressions'] += (int)$row['impressions'];
            $rows[$sku]['clicks'] += (int)$row['clicks'];
        }
        return $rows;
    }

    /** @param resource $stream */
    private static function line($stream): ?string
    {
        $line = fgets($stream, self::LINE_LIMIT + 1);
        if ($line === false) {
            if (!feof($stream)) {
                throw new LocalizedException(__('Could not read the metrics CSV.'));
            }
            return null;
        }
        if (
            (!feof($stream) && !str_ends_with($line, "\n")) || ftell($stream) > self::FILE_LIMIT
            || !mb_check_encoding($line, 'UTF-8') || str_contains($line, "\0")
        ) {
            throw new LocalizedException(__('Use UTF-8 CSV rows no longer than 4 KB in a file no larger than 32 MB.'));
        }
        return rtrim($line, "\r\n");
    }

    private static function value(string $value, string $pattern, int $row): int|float|null
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match($pattern, $value)) {
            throw new LocalizedException(__('Invalid numeric value on metrics CSV row %1.', $row));
        }
        return str_contains($value, '.') ? (float)$value : (int)$value;
    }
}
