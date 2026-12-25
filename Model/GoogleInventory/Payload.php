<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\GoogleInventory;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Remote\Failure;

final class Payload
{
    private const LOCAL_STOCK = ['limited_availability', 'on_display_to_order'];
    private const PICKUP_SLA = [
        'same_day' => 'SAME_DAY', 'next_day' => 'NEXT_DAY', '2-day' => 'TWO_DAY', '3-day' => 'THREE_DAY',
        '4-day' => 'FOUR_DAY', '5-day' => 'FIVE_DAY', '6-day' => 'SIX_DAY', 'multi-week' => 'MULTI_WEEK',
    ];

    public static function attributes(string $kind, array $row, array $mapping): array
    {
        $local = $kind === 'local';
        $attributes = [];
        $availability = $row['availability'] ?? '';
        if ($availability !== '') {
            $allowed = ['in_stock', 'out_of_stock', ...($local ? self::LOCAL_STOCK : [])];
            if (($mapping['availability'] ?? '') === '' || !in_array($availability, $allowed, true)) {
                throw new Failure('inventory_availability_requires_location_mapping');
            }
            $attributes['availability'] = strtoupper($availability);
        } elseif ($local) {
            throw new Failure('local_inventory_availability_missing');
        }

        foreach (['price' => 'price', 'sale_price' => 'salePrice'] as $field => $key) {
            if (($row[$field] ?? '') !== '') {
                $attributes[$key] = self::price($row[$field]);
            }
        }
        if (!$attributes || isset($attributes['salePrice']) && (!isset($attributes['price'])
            || $attributes['salePrice']['currencyCode'] !== $attributes['price']['currencyCode']
            || (int)$attributes['salePrice']['amountMicros'] >= (int)$attributes['price']['amountMicros'])
        ) {
            throw new Failure('invalid_inventory_price_or_availability');
        }

        if (($row['sale_price_effective_date'] ?? '') !== '') {
            $channel = $local ? 'google_local_inventory' : 'google_regional_inventory';
            if (!isset($attributes['salePrice']) || Fields::invalidReason('sale_price_effective_date', $channel, $row) !== null) {
                throw new Failure('invalid_inventory_sale_period');
            }
            [$from, $to] = explode('/', $row['sale_price_effective_date']);
            $utc = new DateTimeZone('UTC');
            $attributes['salePriceEffectiveDate'] = [
                'startTime' => (new DateTimeImmutable($from, $utc))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
                'endTime' => (new DateTimeImmutable($to, $utc))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            ];
        }

        if ($local) {
            $attributes += self::localAttributes($row, $mapping, $availability);
        }
        return $attributes;
    }

    private static function localAttributes(array $row, array $mapping, string $availability): array
    {
        $attributes = [];
        $quantity = $row['quantity'] ?? '';
        if ($quantity !== '') {
            if (($mapping['quantity'] ?? '') === '' || !preg_match('/\A[0-9]{1,9}\z/', $quantity)
                || ($availability === 'out_of_stock' && (int)$quantity > 0)
                || (in_array($availability, ['in_stock', 'limited_availability'], true) && (int)$quantity === 0)
            ) {
                throw new Failure('invalid_local_inventory_quantity');
            }
            $attributes['quantity'] = (string)(int)$quantity;
        }
        $method = $row['pickup_method'] ?? '';
        $sla = $row['pickup_sla'] ?? '';
        if ($method !== '' || $sla !== '') {
            if ($method === 'not_supported' && $sla === '') {
                $attributes['pickupMethod'] = 'NOT_SUPPORTED';
            } elseif (in_array($method, ['buy', 'reserve', 'ship_to_store'], true) && isset(self::PICKUP_SLA[$sla])) {
                $attributes['pickupMethod'] = strtoupper($method);
                $attributes['pickupSla'] = self::PICKUP_SLA[$sla];
            } else {
                throw new Failure('invalid_local_inventory_pickup');
            }
        }
        return $attributes;
    }

    private static function price(string $amount): array
    {
        if (!preg_match('/\A([0-9]{1,12})(?:\.([0-9]{1,6}))? ([A-Z]{3})\z/', $amount, $matches)) {
            throw new Failure('invalid_inventory_price');
        }
        return [
            'amountMicros' => ltrim($matches[1] . str_pad($matches[2], 6, '0'), '0') ?: '0',
            'currencyCode' => $matches[3],
        ];
    }
}
