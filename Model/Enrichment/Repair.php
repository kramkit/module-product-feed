<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Enrichment;

use KramKit\ProductFeed\Model\Channel\Fields;

/** Only correct an identified defect using the same offer's values. Never mutate the catalog. */
final class Repair
{
    public function apply(array &$row, array $product, string $channel, array $findings): array
    {
        $changes = [];
        foreach ($findings as $finding) {
            $field = $finding['field'];
            $reason = $finding['code'];
            $old = $row[$field] ?? '';
            if (isset($changes[$field]) || !is_string($old) || !mb_check_encoding($old, 'UTF-8')) {
                continue;
            }
            $value = match (true) {
                $field === 'gtin' && $reason === 'invalid_gtin_format'
                    && preg_match('/\A[0-9\p{Zs}\t-]+\z/u', $old) === 1
                    => preg_replace('/[\p{Zs}\t-]+/u', '', $old),
                $reason === 'missing_required_field' && in_array($field, ['title', 'description'], true)
                    => $product['attributes'][$field === 'title' ? 'name' : 'short_description'] ?? '',
                $reason === 'missing_required_field' && in_array($field, ['color', 'size', 'pattern', 'material'], true)
                    => $product['variant_options'][$field] ?? '',
                in_array($field, ['title', 'description'], true)
                    && in_array($reason, ['invalid_catalog_cell', 'field_too_long'], true)
                    => $this->text($old, $reason, $field, $channel),
                in_array($field, ['condition', 'age_group', 'gender'], true)
                    && str_starts_with($reason, 'invalid_') => strtolower(trim($old)),
                default => null,
            };
            if (!is_string($value) || $value === $old || Fields::isBlank($value)
                || Fields::invalidReason($field, $channel, [$field => $value] + $row) !== null) {
                continue;
            }
            $row[$field] = $value;
            $changes[$field] = [
                'severity' => 'info', 'field' => $field, 'code' => 'repaired_' . $field,
                'message' => (string)__('Repaired %1 in the exported offer after %2. Check the mapped value.', $field, $reason),
            ];
        }
        return array_values($changes);
    }

    private function text(string $text, string $reason, string $field, string $channel): string
    {
        if ($reason === 'invalid_catalog_cell') {
            return trim((string)preg_replace('/[,\r\n]+/', ' ', $text));
        }
        $limit = Fields::characterLimit($field, $channel);
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        if ($limit !== null && mb_strlen($text, 'UTF-8') > $limit) {
            $text = rtrim(mb_substr($text, 0, $limit, 'UTF-8'));
        }
        return $text;
    }
}
