<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Builder;

use JsonException;
use Magento\Framework\Exception\LocalizedException;

/** Validates and runs the same bounded rule language for preview, audit and export. */
final class Rules
{
    public const MAX_BYTES = 32768;
    public const GROUP_DEPTH = 4;
    public const MAX_CONDITIONS = 64;
    public const MAX_TRANSFORMS = 24;
    public const MAX_PARTS = 8;

    public const PRODUCT_SOURCES = ['sku', 'type', 'parent_sku', 'effective_price'];
    public const OFFER_SOURCES = ['id', 'link', 'image_link', 'price', 'sale_price', 'availability', 'item_group_id'];

    private const TEXT_OPERATORS = ['equal', 'not_equal', 'contains', 'starts_with'];
    private const NUMBER_OPERATORS = ['greater', 'at_least', 'less', 'at_most'];
    private const EMPTY_OPERATORS = ['empty', 'not_empty'];
    private const MATH_OPERATORS = ['add', 'subtract', 'multiply', 'divide'];

    public function normalize(string $json, array $attributes, array $mapping): string
    {
        $rules = $this->prepare($json);
        if (array_diff(array_keys($rules), ['filter', 'transforms'])) {
            throw $this->invalid();
        }

        $references = $this->referenceOptions($attributes, $mapping);
        $conditions = self::MAX_CONDITIONS;
        $normalized = [];
        if (array_key_exists('filter', $rules)) {
            $filter = $this->group($rules['filter'], $references, $conditions, 1);
            if ($filter['children'] !== []) {
                $normalized['filter'] = $filter;
            }
        }
        if (array_key_exists('transforms', $rules)) {
            if (!is_array($rules['transforms']) || !array_is_list($rules['transforms'])
                || count($rules['transforms']) > self::MAX_TRANSFORMS
            ) {
                throw $this->invalid();
            }
            foreach ($rules['transforms'] as $transform) {
                $normalized['transforms'][] = $this->transformation($transform, $mapping, $references, $conditions);
            }
        }

        $json = $normalized === [] ? '' : json_encode(
            $normalized,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (strlen($json) > self::MAX_BYTES) {
            throw new LocalizedException(__('The feed rules exceed the allowed size.'));
        }

        return $json;
    }

    public function attributes(string $json): array
    {
        $codes = [];
        $rules = $this->prepare($json);
        array_walk_recursive($rules, static function ($value, $key) use (&$codes): void {
            if ($key === 'ref' && is_string($value) && preg_match('/\A(?:attribute|parent)\.([a-z][a-z0-9_]*)\z/', $value, $match)) {
                $codes[$match[1]] = true;
            }
        });

        return array_keys($codes);
    }

    public function prepare(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new LocalizedException(__('The feed rules exceed the allowed size.'));
        }
        $json = trim($json);
        if ($json === '') {
            return [];
        }
        try {
            $rules = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw $this->invalid();
        }
        if (!str_starts_with($json, '{') || !is_array($rules)) {
            throw $this->invalid();
        }

        return $rules;
    }

    public function matches(array $prepared, array $product, array $row): bool
    {
        return !isset($prepared['filter']) || $this->testGroup($prepared['filter'], $product, $row);
    }

    public function transform(array $prepared, array $product, array $row): array
    {
        foreach ($prepared['transforms'] ?? [] as $step) {
            $field = $step['field'];
            $value = $row[$field] ?? '';
            $result = match ($step['type']) {
                'trim' => $this->trim($value),
                'lower' => mb_strtolower($value, 'UTF-8'),
                'upper' => mb_strtoupper($value, 'UTF-8'),
                'set' => $this->read($step['value'], $product, $row),
                'concat' => $this->concatenate($step, $product, $row),
                'math' => $this->calculate($step, $product, $row),
                'if' => $this->conditional($step, $product, $row),
                default => throw $this->invalid(),
            };
            if ($result !== null) {
                $row[$field] = $result;
            }
        }

        return $row;
    }

    private function referenceOptions(array $attributes, array $mapping): array
    {
        $options = [];
        foreach (array_keys($attributes) as $code) {
            if (preg_match('/\A[a-z][a-z0-9_]*\z/', (string)$code)) {
                $options['attribute.' . $code] = $options['parent.' . $code] = true;
            }
        }
        foreach (array_merge(self::OFFER_SOURCES, array_keys($mapping)) as $field) {
            $options['field.' . $field] = true;
        }
        foreach (self::PRODUCT_SOURCES as $source) {
            $options['product.' . $source] = true;
        }

        return $options;
    }

    private function transformation(mixed $value, array $mapping, array $references, int &$conditions): array
    {
        if (!is_array($value)) {
            throw $this->invalid();
        }
        $field = $value['field'] ?? null;
        $type = $value['type'] ?? null;
        if (!is_string($field) || !array_key_exists($field, $mapping) || in_array($field, self::OFFER_SOURCES, true)) {
            throw new LocalizedException(__('Select a mappable feed field for each transformation.'));
        }
        $step = ['field' => $field, 'type' => $type];
        $extra = match ($type) {
            'trim', 'lower', 'upper' => [],
            'set' => ['value' => $this->operand($value['value'] ?? null, $references)],
            'concat' => $this->concatStep($value, $references),
            'math' => $this->mathStep($value, $field, $references),
            'if' => $this->ifStep($value, $references, $conditions),
            default => throw $this->invalid(),
        };
        if (array_diff_key($value, $step + $extra)) {
            throw $this->invalid();
        }

        return $step + $extra;
    }

    private function concatStep(array $step, array $references): array
    {
        $parts = $step['parts'] ?? null;
        if (!is_array($parts) || !array_is_list($parts) || $parts === [] || count($parts) > self::MAX_PARTS) {
            throw $this->invalid();
        }

        return [
            'parts' => array_map(fn($part) => $this->operand($part, $references), $parts),
            'separator' => $this->text($step['separator'] ?? '', 40),
        ];
    }

    private function mathStep(array $step, string $field, array $references): array
    {
        if (!preg_match('/\Acustom_label_[0-4]\z/', $field)) {
            throw new LocalizedException(__('Arithmetic can only update Custom label 0 through Custom label 4.'));
        }
        $operator = $step['operator'] ?? null;
        $decimals = $step['decimals'] ?? 2;
        if (!in_array($operator, self::MATH_OPERATORS, true) || !is_int($decimals) || $decimals < 0 || $decimals > 6) {
            throw $this->invalid();
        }
        $left = $this->operand($step['left'] ?? null, $references, true);
        $right = $this->operand($step['right'] ?? null, $references, true);
        if ($operator === 'divide' && $right['kind'] === 'text' && $this->number($right['value']) === 0.0) {
            throw new LocalizedException(__('Enter a divisor other than zero.'));
        }

        return ['operator' => $operator, 'left' => $left, 'right' => $right, 'decimals' => $decimals];
    }

    private function ifStep(array $step, array $references, int &$conditions): array
    {
        $when = $this->group($step['when'] ?? null, $references, $conditions, 1);
        if ($when['children'] === []) {
            throw new LocalizedException(__('Add at least one condition to each If/then rule.'));
        }
        $result = ['when' => $when, 'then' => $this->operand($step['then'] ?? null, $references)];
        if (array_key_exists('otherwise', $step)) {
            $result['otherwise'] = $this->operand($step['otherwise'], $references);
        }

        return $result;
    }

    private function group(mixed $input, array $references, int &$remaining, int $depth): array
    {
        if (!is_array($input) || array_diff(array_keys($input), ['mode', 'children']) || $depth > self::GROUP_DEPTH) {
            throw $this->invalid();
        }
        $mode = $input['mode'] ?? null;
        $children = $input['children'] ?? null;
        if (!in_array($mode, ['all', 'any'], true) || !is_array($children) || !array_is_list($children)) {
            throw $this->invalid();
        }
        if (!$children && $depth > 1) {
            throw new LocalizedException(__('Add conditions to nested groups or remove the empty groups.'));
        }
        $group = ['mode' => $mode, 'children' => []];
        foreach ($children as $child) {
            if (--$remaining < 0 || !is_array($child)) {
                throw $this->invalid();
            }
            $group['children'][] = array_key_exists('mode', $child)
                ? $this->group($child, $references, $remaining, $depth + 1)
                : $this->condition($child, $references);
        }

        return $group;
    }

    private function condition(array $condition, array $references): array
    {
        $operator = $condition['op'] ?? null;
        if (!in_array($operator, array_merge(self::TEXT_OPERATORS, self::NUMBER_OPERATORS, self::EMPTY_OPERATORS), true)) {
            throw $this->invalid();
        }
        $left = $this->operand($condition['left'] ?? null, $references);
        if ($left['kind'] !== 'source') {
            throw $this->invalid();
        }
        $result = ['left' => $left, 'op' => $operator];
        if (!in_array($operator, self::EMPTY_OPERATORS, true)) {
            $result['right'] = $this->operand(
                $condition['right'] ?? null,
                $references,
                in_array($operator, self::NUMBER_OPERATORS, true),
            );
        }
        if (array_diff_key($condition, $result)) {
            throw $this->invalid();
        }

        return $result;
    }

    private function operand(mixed $operand, array $references, bool $numeric = false): array
    {
        if (!is_array($operand)) {
            throw $this->invalid();
        }
        $kind = $operand['kind'] ?? null;
        if ($kind === 'source' && count($operand) === 2) {
            $ref = $operand['ref'] ?? null;
            if (!is_string($ref) || !isset($references[$ref])) {
                throw new LocalizedException(__('Select an available source for each feed rule.'));
            }
            return ['kind' => 'source', 'ref' => $ref];
        }
        if ($kind === 'text' && count($operand) === 2) {
            $value = $this->text($operand['value'] ?? null, 500);
            if ($numeric && $this->number($value) === null) {
                throw new LocalizedException(__('Use a number with a decimal point in numeric rules.'));
            }
            return ['kind' => 'text', 'value' => $value];
        }

        throw $this->invalid();
    }

    private function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit
            || !preg_match('/\A[\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', $value)
        ) {
            throw new LocalizedException(__('A feed rule value is too long or contains invalid text.'));
        }

        return $value;
    }

    private function testGroup(array $group, array $product, array $row): bool
    {
        $all = $group['mode'] === 'all';
        foreach ($group['children'] as $child) {
            $match = isset($child['mode'])
                ? $this->testGroup($child, $product, $row)
                : $this->testCondition($child, $product, $row);
            if ($match !== $all) {
                return $match;
            }
        }

        return $all || $group['children'] === [];
    }

    private function testCondition(array $condition, array $product, array $row): bool
    {
        $left = $this->read($condition['left'], $product, $row);
        $operator = $condition['op'];
        if (in_array($operator, self::EMPTY_OPERATORS, true)) {
            return ($this->trim($left) === '') === ($operator === 'empty');
        }
        $right = $this->read($condition['right'], $product, $row);
        if (in_array($operator, self::NUMBER_OPERATORS, true)) {
            $left = $this->number($left, $condition['left']);
            $right = $this->number($right, $condition['right']);
            if ($left === null || $right === null) {
                return false;
            }
            return match ($operator) {
                'greater' => $left > $right,
                'at_least' => $left >= $right,
                'less' => $left < $right,
                'at_most' => $left <= $right,
            };
        }

        return match ($operator) {
            'equal' => $left === $right,
            'not_equal' => $left !== $right,
            'contains' => $right !== '' && str_contains($left, $right),
            'starts_with' => $right !== '' && str_starts_with($left, $right),
            default => throw $this->invalid(),
        };
    }

    private function read(array $operand, array $product, array $row): string
    {
        if ($operand['kind'] === 'text') {
            return $operand['value'];
        }
        [$scope, $field] = explode('.', $operand['ref'], 2);
        $value = match ($scope) {
            'attribute' => $product['attributes'][$field] ?? '',
            'parent' => $product['parent_attributes'][$field] ?? '',
            'field' => $row[$field] ?? '',
            'product' => $field === 'effective_price'
                ? (($row['sale_price'] ?? '') ?: ($row['price'] ?? ''))
                : ($product[$field] ?? ''),
            default => throw $this->invalid(),
        };

        return (string)$value;
    }

    private function number(string $value, array $operand = []): ?float
    {
        $value = $this->trim($value);
        $allowCurrency = in_array(
            $operand['ref'] ?? '',
            ['field.price', 'field.sale_price', 'product.effective_price'],
            true,
        );
        $pattern = $allowCurrency
            ? '/\A([+-]?[0-9]{1,15}(?:\.[0-9]{1,9})?)(?: [A-Z]{3})?\z/'
            : '/\A([+-]?[0-9]{1,15}(?:\.[0-9]{1,9})?)\z/';

        return preg_match($pattern, $value, $match) ? (float)$match[1] : null;
    }

    private function concatenate(array $step, array $product, array $row): string
    {
        $values = [];
        foreach ($step['parts'] as $part) {
            $value = $this->read($part, $product, $row);
            if ($this->trim($value) !== '') {
                $values[] = $value;
            }
        }

        return implode($step['separator'], $values);
    }

    private function calculate(array $step, array $product, array $row): ?string
    {
        $left = $this->number($this->read($step['left'], $product, $row), $step['left']);
        $right = $this->number($this->read($step['right'], $product, $row), $step['right']);
        if ($left === null || $right === null || ($step['operator'] === 'divide' && $right === 0.0)) {
            return null;
        }
        $value = match ($step['operator']) {
            'add' => $left + $right,
            'subtract' => $left - $right,
            'multiply' => $left * $right,
            'divide' => $left / $right,
            default => throw $this->invalid(),
        };

        return abs($value) < 1e15 ? number_format($value, $step['decimals'], '.', '') : null;
    }

    private function conditional(array $step, array $product, array $row): ?string
    {
        if ($this->testGroup($step['when'], $product, $row)) {
            return $this->read($step['then'], $product, $row);
        }

        return isset($step['otherwise']) ? $this->read($step['otherwise'], $product, $row) : null;
    }

    private function trim(string $value): string
    {
        return preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value) ?? trim($value);
    }

    private function invalid(): LocalizedException
    {
        return new LocalizedException(__('Check the structure and limits of the feed rules.'));
    }
}
