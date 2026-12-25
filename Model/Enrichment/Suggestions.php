<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Enrichment;

use KramKit\ProductFeed\Model\Channel\Fields;
use Magento\Framework\Exception\LocalizedException;

/** Content suggestions reuse facts observed in the publication or the exact child SKU. */
final class Suggestions
{
    public const COLUMNS = ['sku', 'title', 'color', 'size', 'material', 'pattern', 'gender', 'age_group'];

    public function variants(array $offer, array $catalog, string $channel): array
    {
        if (empty($offer['item_group_id'])) {
            return [];
        }
        $values = [];
        foreach (array_slice(self::COLUMNS, 2) as $field) {
            $value = $catalog[$field] ?? '';
            if (!is_string($value) || Fields::isBlank($value) || !Fields::isBlank($offer[$field] ?? '')) {
                continue;
            }
            $value = trim($value);
            if (in_array($field, ['gender', 'age_group'], true)) {
                $value = strtolower($value);
            }
            if (!Fields::isSpreadsheetFormula($value)
                && Fields::invalidReason($field, $channel, [$field => $value]) === null) {
                $values[$field] = $value;
            }
        }
        return $values;
    }

    /** Return only the public content facts needed to draft a candidate title. */
    public function titleFacts(array $offer, string $channel): array
    {
        $facts = [];
        foreach (['title', 'brand', 'color', 'size', 'material'] as $field) {
            $value = $offer[$field] ?? '';
            if (!is_string($value) || Fields::isBlank($value) || Fields::isSpreadsheetFormula($value)
                || Fields::invalidReason($field, $channel, [$field => $value]) !== null
                || preg_match('~https?://~i', $value)) {
                continue;
            }
            $facts[$field] = $value;
        }
        if (!isset($facts['title'])) {
            return [];
        }
        $previous = [$facts['title']];
        foreach (array_slice($facts, 1, null, true) as $field => $value) {
            $duplicate = false;
            foreach ($previous as $text) {
                if ($this->contains($text, $value)) {
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) {
                unset($facts[$field]);
            } else {
                $previous[] = $value;
            }
        }
        return $facts;
    }

    public function title(array $facts, array $order, string $channel): string
    {
        if (count($order) < 2 || !in_array('title', $order, true)) {
            return '';
        }
        $title = '';
        foreach ($order as $field) {
            if (!is_string($field) || !isset($facts[$field])) {
                return '';
            }
            $candidate = $title === '' ? $facts[$field] : $title . ' – ' . $facts[$field];
            if (Fields::invalidReason('title', $channel, ['title' => $candidate]) !== null) {
                if ($field === 'title') {
                    return '';
                }
                continue;
            }
            $title = $candidate;
        }
        return $title === $facts['title'] ? '' : $title;
    }

    public function csv(array $changes, string $channel): string
    {
        $lines = [];
        $size = 0;
        foreach ([self::COLUMNS, ...$changes] as $index => $row) {
            $values = $index === 0 ? $row : array_map(static fn(string $key): string => $row[$key] ?? '', self::COLUMNS);
            $line = '"' . implode('","', array_map(static fn(string $value): string => str_replace('"', '""', $value), $values)) . "\"\r\n";
            $size += strlen($line);
            if ($size > Supplement::MAX_BYTES) {
                throw new LocalizedException(__('Generate a smaller suggestion batch to fit the supplemental file limit.'));
            }
            $lines[] = $line;
        }
        $csv = implode('', $lines);
        Supplement::normalize(['supplement_data' => $csv, 'channel' => $channel]);
        return $csv;
    }

    private function contains(string $text, string $fragment): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($fragment, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1;
    }
}
