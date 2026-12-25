<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Failure;

final class Offer
{
    public static function values(array $row, string $currency): array
    {
        $sku = $row['id'] ?? null;
        if (!is_string($sku) || $sku === '' || trim($sku) !== $sku || strlen($sku) > 255
            || preg_match('/[\p{C}]/u', $sku) !== 0 || in_array($sku, ['.', '..'], true)
        ) {
            throw new Failure('invalid_marketplace_sku');
        }
        $quantity = self::quantity($row['quantity'] ?? null);
        if ($quantity === null) {
            throw new Failure('invalid_marketplace_quantity');
        }
        $price = '';
        foreach (['price', 'sale_price'] as $field) {
            $value = $row[$field] ?? '';
            if ($field === 'sale_price' && $value === '') {
                continue;
            }
            if (!is_string($value) || !str_ends_with($value, ' ' . $currency)) {
                throw new Failure('unexpected_marketplace_currency');
            }
            $normalized = self::money(substr($value, 0, -4), $currency);
            if ($normalized === null || $normalized === '0.00 ' . $currency) {
                throw new Failure('invalid_marketplace_price');
            }
            if ($price !== '' && (float)$normalized >= (float)$price) {
                throw new Failure('invalid_marketplace_discount');
            }
            $price = $normalized;
        }
        return ['sku' => $sku, 'price' => $price, 'amount' => substr($price, 0, -4), 'quantity' => $quantity];
    }

    public static function money(mixed $amount, mixed $currency): ?string
    {
        if ((!is_int($amount) && !is_string($amount) && !is_float($amount)) || !is_string($currency)
            || !preg_match('/^[A-Z]{3}$/D', $currency)
            || !preg_match('/^(\d{1,12})(?:\.(\d{1,2})0*)?$/D', (string)$amount, $matches)
        ) {
            return null;
        }
        $whole = ltrim($matches[1], '0');
        return ($whole === '' ? '0' : $whole) . '.' . str_pad($matches[2] ?? '', 2, '0') . ' ' . $currency;
    }

    public static function quantity(mixed $value): ?int
    {
        if (!(is_string($value) || is_int($value) || is_float($value)) || !preg_match('/^\d{1,9}$/D', (string)$value)) {
            return null;
        }
        return (int)$value;
    }
}
