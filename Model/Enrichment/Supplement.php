<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Enrichment;

use KramKit\ProductFeed\Model\Channel\Fields;
use Magento\Framework\Exception\LocalizedException;

/** A profile-local, exact SKU join over validated merchant data. */
final class Supplement
{
    public const MAX_BYTES = 2097152;
    private const MAX_ROWS = 25000;

    private array $rows;
    private array $copy;
    private array $matched = [];
    private array $changed = [];
    private int $cellsChanged = 0;
    private string $mode;

    public function __construct(array $definition)
    {
        $definition += self::defaults();
        $this->rows = self::parse($definition);
        $this->copy = self::parse($definition, true);
        $this->mode = $definition['supplement_mode'];
    }

    public static function defaults(): array
    {
        return ['supplement_data' => '', 'supplement_copy_data' => '', 'supplement_format' => 'csv', 'supplement_mode' => 'fill'];
    }

    public static function columns(): array
    {
        return [
            'title', 'description', 'brand', 'gtin', 'mpn', 'color', 'size', 'material', 'pattern',
            'gender', 'age_group', 'google_product_category', 'product_type',
            'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4',
        ];
    }

    public static function normalize(array $definition): array
    {
        $definition += self::defaults();
        self::parse($definition);
        self::parse($definition, true);
        return $definition;
    }

    public static function approvedCopyRows(array $definition): array
    {
        return self::parse($definition + self::defaults(), true);
    }

    public static function validSku(string $sku): bool
    {
        return preg_match('/\A[^\p{C}]{1,255}\z/u', $sku) === 1
            && preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z/u', $sku) !== 1
            && !Fields::isSpreadsheetFormula($sku);
    }

    public function apply(array $row): array
    {
        $key = 'sku:' . ($row['id'] ?? '');
        if (!isset($this->rows[$key]) && !isset($this->copy[$key])) {
            return $row;
        }

        $this->matched[$key] = true;
        foreach (($this->copy[$key] ?? []) + ($this->rows[$key] ?? []) as $field => $value) {
            $previous = $row[$field] ?? '';
            if ($previous === $value || (!isset($this->copy[$key][$field]) && $this->mode === 'fill' && !Fields::isBlank($previous))) {
                continue;
            }
            $row[$field] = $value;
            $this->changed[$key] = true;
            ++$this->cellsChanged;
        }
        return $row;
    }

    public function summary(): array
    {
        $rows = count($this->rows + $this->copy);
        return [
            'rows' => $rows,
            'matched' => count($this->matched),
            'changed' => count($this->changed),
            'unused' => $rows - count($this->matched),
            'cells_changed' => $this->cellsChanged,
        ];
    }

    private static function parse(array $definition, bool $copy = false): array
    {
        $data = $definition[$copy ? 'supplement_copy_data' : 'supplement_data'];
        $format = $copy ? 'csv' : $definition['supplement_format'];
        $mode = $definition['supplement_mode'];
        if (!in_array($format, ['csv', 'tsv'], true) || !in_array($mode, ['fill', 'override'], true)) {
            throw new LocalizedException(__('Select a supported supplemental file format and join mode.'));
        }
        if (!is_string($data) || strlen($data) > self::MAX_BYTES || !mb_check_encoding($data, 'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $data)) {
            throw new LocalizedException(__('Use UTF-8 for supplemental data and limit the file to 2 MiB.'));
        }

        $records = self::records($data, $format === 'tsv' ? "\t" : ',');
        if (!$records->valid()) {
            return [];
        }
        $columns = $records->current();
        if ($columns[0] !== 'sku' || count($columns) < 2 || count(array_unique($columns)) !== count($columns)
            || array_diff($columns, $copy ? ['sku', 'title', 'description'] : ['sku', ...self::columns()])) {
            throw new LocalizedException(__('Start the supplement with a sku column and unique supported content columns.'));
        }

        $rows = [];
        for ($records->next(); $records->valid(); $records->next()) {
            $record = $records->key();
            $values = $records->current();
            $sku = $values[0];
            if (count($values) !== count($columns) || !self::validSku($sku)) {
                throw new LocalizedException(__('Check the SKU and column count in supplemental record %1.', $record));
            }
            $key = 'sku:' . $sku;
            if (isset($rows[$key])) {
                throw new LocalizedException(__('Supplemental record %1 repeats a SKU. Use one record per SKU.', $record));
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new LocalizedException(__('Limit the supplement to 25,000 SKU records per profile.'));
            }

            $row = [];
            foreach (array_slice($columns, 1, null, true) as $index => $field) {
                $raw = $values[$index];
                if (Fields::isBlank($raw)) {
                    continue;
                }
                $value = trim($raw);
                if (in_array($field, ['gender', 'age_group'], true)) {
                    $value = strtolower($value);
                }
                if (Fields::isSpreadsheetFormula($raw)
                    || Fields::invalidReason($field, $definition['channel'] ?? 'google', [$field => $value]) !== null) {
                    throw new LocalizedException(__('Check the %1 value in supplemental record %2.', $field, $record));
                }
                $row[$field] = $value;
            }
            if (!$row) {
                throw new LocalizedException(__('Enter at least one content value in supplemental record %1.', $record));
            }
            $rows[$key] = $row;
        }
        return $rows;
    }

    /** Reject malformed quoting and split on record boundaries even inside multiline descriptions. */
    private static function records(string $data, string $separator): \Generator
    {
        $offset = str_starts_with($data, "\xef\xbb\xbf") ? 3 : 0;
        $record = 1;
        $delimiter = preg_quote($separator, '/');
        $pattern = '/\G(?:"((?:[^"]++|"")*+)"|([^"' . $delimiter . '\r\n]*+))('
            . $delimiter . '|\r\n|\r|\n|\z)/';
        $maxColumns = count(self::columns()) + 1;
        while ($offset < strlen($data)) {
            $cells = [];
            do {
                if (count($cells) >= $maxColumns
                    || preg_match($pattern, $data, $parts, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                    throw new LocalizedException(__('Check separators and double quotes in supplemental record %1.', $record));
                }
                $cells[] = $parts[1] === null ? $parts[2] : str_replace('""', '"', $parts[1]);
                $offset += strlen($parts[0]);
            } while ($parts[3] === $separator);
            if ($cells !== ['']) {
                yield $record => $cells;
            }
            ++$record;
        }
    }
}
