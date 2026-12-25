<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

use KramKit\ProductFeed\Model\Publication\Buffer;

/** Stable discovery upload with typed destinations, image lists and variant attributes. */
final class Discovery
{
    private const OPTIONS = ['color', 'size', 'material', 'gender', 'age_group'];
    private array $preview = [];

    public static function countries(string $value): array
    {
        $codes = array_map('trim', explode(',', $value));
        return array_diff($codes, ['US', 'CA', 'MX']) || count(array_unique($codes)) !== count($codes) ? [] : $codes;
    }

    public static function record(array $fields): array
    {
        $fields = array_filter($fields, static fn(string $value): bool => $value !== '');
        $fields['target_countries'] = self::countries($fields['target_countries'] ?? '');
        if (isset($fields['additional_image_urls'])) {
            $fields['additional_image_urls'] = array_map('trim', explode(',', $fields['additional_image_urls']));
        }
        if (isset($fields['group_id'])) {
            $fields['listing_has_variations'] = true;
            $fields['variant_dict'] = (object)array_intersect_key($fields, array_flip(self::OPTIONS));
        }
        return $fields;
    }

    /** Rebuild from canonical scalar values to reject extra keys, wrong types and inconsistent options. */
    public static function verify(\stdClass $record, string $text): bool
    {
        $columns = Presets::get('chatgpt')['fields'];
        $row = [];
        foreach ($columns as $field => $name) {
            $value = $record->$name ?? '';
            if (in_array($name, ['target_countries', 'additional_image_urls'], true) && $value !== '') {
                if (!is_array($value) || array_filter($value, 'is_string') !== $value) {
                    return false;
                }
                $value = implode(',', $value);
            }
            if (!is_string($value)) {
                return false;
            }
            $row[$field] = $value;
        }
        foreach ($row as $field => $value) {
            if (Fields::invalidReason($field, 'chatgpt', $row) !== null || ($value !== '' && Fields::isBlank($value))) {
                return false;
            }
        }
        $expected = self::record(array_combine(array_values($columns), $row));
        if (isset($expected['group_id']) && ($expected['group_id'] === $expected['item_id']
            || !(array)$expected['variant_dict'])) {
            return false;
        }
        return json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) === $text;
    }

    public function inspectGroup(array $row, ?Buffer $buffer, string $channel = 'chatgpt'): array
    {
        $values = Fields::normalized($row, $channel);
        if (!isset($values['item_group_id'])) {
            return [];
        }
        $axes = $channel === 'chatgpt' ? self::OPTIONS : [...self::OPTIONS, 'pattern'];
        $options = array_intersect_key($values, array_flip($axes));
        $mask = 0;
        foreach ($axes as $index => $field) {
            if (isset($options[$field])) {
                $mask |= 1 << $index;
            }
        }
        $group = 'g' . hash('sha256', $values['item_group_id']);
        $combination = 'o' . hash('sha256', $group . json_encode($options, JSON_THROW_ON_ERROR));
        $prior = $buffer?->first($group) ?? ($this->preview[$group] ?? 0);
        $duplicate = $buffer?->first($combination) ?? ($this->preview[$combination] ?? 0);
        if (($prior && $prior !== $mask) || $duplicate || !$mask) {
            return [[
                'field' => 'item_group_id', 'severity' => 'error', 'code' => 'inconsistent_group_options',
                'message' => (string)__('Use the same option names and a unique selection for each variant in the group.'),
            ]];
        }
        $claims = [$combination => 1];
        if (!$prior) {
            $claims[$group] = $mask;
        }
        foreach ($claims as $key => $value) {
            if ($buffer) {
                $buffer->claim($key, $value);
            } else {
                $this->preview[$key] = $value;
            }
        }
        return [];
    }
}
