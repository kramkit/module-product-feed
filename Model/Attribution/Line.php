<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

class Line
{
    public const TYPES = ['simple', 'virtual', 'downloadable'];
    public const FIELDS = [
        'qty_ordered', 'qty_canceled', 'qty_refunded', 'base_row_total', 'base_discount_amount',
        'base_amount_refunded', 'base_discount_refunded',
    ];

    public static function totals(array $line): array
    {
        $ordered = max(0.0, (float)$line['qty_ordered']);
        $canceled = min($ordered, max(0.0, (float)$line['qty_canceled']));
        $remaining = max(0.0, $ordered - $canceled - max(0.0, (float)$line['qty_refunded']));
        if ($ordered <= 0.0 || round($remaining, 4) <= 0.0) {
            return ['units' => 0.0, 'revenue' => 0.0, 'cost' => 0.0];
        }
        $orderedRevenue = (float)$line['base_row_total'] - (float)$line['base_discount_amount'];
        $refundedRevenue = (float)$line['base_amount_refunded'] - (float)$line['base_discount_refunded'];
        $unitCost = (float)$line['base_cost'];
        return [
            'units' => $remaining,
            'revenue' => max(0.0, $orderedRevenue * (1.0 - $canceled / $ordered) - $refundedRevenue),
            'cost' => $unitCost > 0.0 ? $unitCost * $remaining : null,
        ];
    }
}
