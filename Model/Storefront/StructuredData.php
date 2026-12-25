<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use DOMElement;
use DOMXPath;
use JsonException;

final class StructuredData
{
    public function inspect(DOMXPath $xpath, string $sku, bool $variant): array
    {
        $products = $groups = $offers = $references = [];
        $invalid = 0;
        foreach ($xpath->query('//script') as $script) {
            if (!$script instanceof DOMElement || strtolower(trim($script->getAttribute('type'))) !== 'application/ld+json') {
                continue;
            }
            try {
                $value = json_decode($script->textContent, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                ++$invalid;
                continue;
            }
            $this->collect($value, $products, $groups, $offers, $references);
        }
        $matching = array_values(array_filter($products, static fn(array $product): bool => self::text($product['sku'] ?? null) === $sku));
        $matchingOffers = array_values(array_filter($offers, static fn(array $offer): bool => self::text($offer['sku'] ?? null) === $sku));
        if (!$variant && !$matching && count($products) === 1 && self::text($products[0]['sku'] ?? null) === null) {
            $matching = $products;
        }
        foreach ($matching as $product) {
            $entries = $product['offers'] ?? [];
            if (!is_array($entries)) {
                continue;
            }
            $entries = array_is_list($entries) ? $entries : [$entries];
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $reference = self::text($entry['@id'] ?? null);
                $entry += $references[$reference] ?? [];
                $offerSku = self::text($entry['sku'] ?? null);
                if (self::hasType($entry, 'Offer') && ($offerSku === null || $offerSku === $sku)) {
                    $matchingOffers[] = $entry;
                }
            }
        }
        $values = [];
        foreach ($matchingOffers as $offer) {
            $specification = $offer['priceSpecification'] ?? [];
            $specification = is_array($specification) && !array_is_list($specification) ? $specification : [];
            $values[] = [
                'price' => self::text($offer['price'] ?? $specification['price'] ?? null),
                'currency' => self::text($offer['priceCurrency'] ?? $specification['priceCurrency'] ?? null),
                'availability' => self::text($offer['availability'] ?? null),
            ];
        }
        return [
            'products' => count($products),
            'groups' => count($groups),
            'invalid_scripts' => $invalid,
            'matched_product' => $matching !== [],
            'offers' => array_values(array_unique($values, SORT_REGULAR)),
        ];
    }

    private function collect(mixed $node, array &$products, array &$groups, array &$offers, array &$references): void
    {
        if (!is_array($node)) {
            return;
        }
        if (self::hasType($node, 'Product') || self::hasType($node, 'ProductModel')) {
            $products[] = $node;
        }
        if (self::hasType($node, 'ProductGroup')) {
            $groups[] = $node;
        }
        if (self::hasType($node, 'Offer')) {
            $offers[] = $node;
            $id = self::text($node['@id'] ?? null);
            if ($id !== null) {
                $references[$id] = $node;
            }
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $this->collect($child, $products, $groups, $offers, $references);
            }
        }
    }

    private static function hasType(array $value, string $type): bool
    {
        $actual = array_filter((array)($value['@type'] ?? []), 'is_string');
        return array_intersect([$type, 'https://schema.org/' . $type, 'http://schema.org/' . $type, 'schema:' . $type], $actual) !== [];
    }

    private static function text(mixed $value): ?string
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            return substr(trim((string)$value), 0, 512);
        }
        if (is_array($value)) {
            return self::text($value['@id'] ?? $value['@value'] ?? null);
        }
        return null;
    }
}
