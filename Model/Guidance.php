<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

/** Optional local knowledge entries. Keep merchant values and credentials out of the advice. */
class Guidance
{
    public function afterSearch(object $subject, array $result, string $query, string $module, array $installed): array
    {
        if ($module !== 'KramKit_ProductFeed' || !isset($installed[$module])) {
            return $result;
        }
        $text = match (true) {
            (bool)preg_match('/variant|color|size|option/i', $query) =>
                __('Preview a child SKU. Map each missing option to its child attribute, review the parent link and run a full audit.'),
            (bool)preg_match('/price|stock|currency/i', $query) =>
                __('Compare the effective price and stock in the changes report with guest prices, store currency, tax display and website stock.'),
            (bool)preg_match('/gtin|brand|identifier/i', $query) =>
                __('Map a genuine GTIN or a brand and manufacturer part number. Keep leading zeros and review duplicate identifiers.'),
            default => __('Review the last verified snapshot and download the changes report. Check removed SKUs before editing filters or thresholds.'),
        };
        array_unshift($result, [
            'kind' => 'guide', 'title' => (string)__('Product Feed and Catalog Audit'),
            'text' => (string)$text, 'url' => null, 'score' => 10,
        ]);
        return array_slice($result, 0, 4);
    }
}
