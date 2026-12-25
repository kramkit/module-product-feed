<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

class Offer
{
    public function map(array $product, array $mapping, array $categoryMap, array $values = []): array
    {
        $row = [
            'id' => $product['sku'],
            'link' => $product['link'],
            'image_link' => $product['image_link'] ?: $product['parent_image_link'],
            'price' => $product['price'],
            'sale_price' => $product['sale_price'],
            'availability' => match ($product['salable']) {
                true => 'in_stock', false => 'out_of_stock', default => '',
            },
            'item_group_id' => $product['parent_sku'],
        ];
        foreach ($mapping as $key => $expression) {
            if ($key === 'availability' && $expression === '') {
                continue;
            }
            $source = $expression === '' ? '' : $this->resolve($expression, $product);
            $row[$key] = $values[$key][$source] ?? $source;
        }
        foreach (['condition', 'gender', 'age_group'] as $field) {
            $row[$field] = strtolower($row[$field]);
        }
        foreach ($categoryMap as $id => $taxonomy) {
            if (in_array($id, $this->categoryIds($product), true)) {
                $row['google_product_category'] = $taxonomy;
                break;
            }
        }
        return $row;
    }

    /** A stock failure or an absent price must reach validation, even with a price or stock filter. */
    public function filter(array $p, array $d): ?string
    {
        if ($p['type'] !== 'configurable' && $p['parent_sku'] === '' && !$p['visible']) {
            return 'hidden_standalone';
        }
        if (!in_array($p['type'], ['simple', 'virtual', 'downloadable', 'configurable'], true)) {
            return 'unsupported_type';
        }
        if ($d['variants'] === 'variants' && $p['parent_sku'] === '' && $p['type'] !== 'configurable') {
            return 'standalone_excluded';
        }
        if ($d['variants'] === 'standalone' && ($p['parent_sku'] !== '' || $p['type'] === 'configurable')) {
            return 'variant_excluded';
        }
        if (
            $d['sku_prefix'] !== '' && !str_starts_with($p['sku'], $d['sku_prefix'])
            && !str_starts_with($p['parent_sku'], $d['sku_prefix'])
        ) {
            return 'sku_filter';
        }
        if ($d['category_ids'] !== '' && !array_intersect(explode(',', $d['category_ids']), $this->categoryIds($p))) {
            return 'category_filter';
        }
        if ($p['type'] !== 'configurable') {
            if ($d['stock'] === 'in_stock' && $p['salable'] === false) {
                return 'stock_filter';
            }
            $value = $p['sale_price'] ?: $p['price'];
            if (
                (float)$value > 0 && (($d['min_price'] !== '' && (float)$value < (float)$d['min_price'])
                || ($d['max_price'] !== '' && (float)$value > (float)$d['max_price']))
            ) {
                return 'price_filter';
            }
        }
        return null;
    }

    private function categoryIds(array $product): array
    {
        return array_map('intval', array_merge($product['category_ids'], $product['parent_category_ids']));
    }

    private function resolve(string $expression, array $product): string
    {
        foreach (explode('|', $expression) as $part) {
            if (str_starts_with($part, '=')) {
                return trim(substr($part, 1));
            }
            $value = str_starts_with($part, 'parent.')
                ? ($product['parent_attributes'][substr($part, 7)] ?? '')
                : ($product['attributes'][$part] ?? '');
            if (trim((string)$value) !== '') {
                return trim((string)$value);
            }
        }
        return '';
    }
}
