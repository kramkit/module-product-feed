<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Optimization;

use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use Magento\Framework\Exception\LocalizedException;

class Approval
{
    private const COLUMNS = ['sku', 'title', 'description'];

    public function merge(array $definition, array $selected): array
    {
        $rows = Supplement::approvedCopyRows($definition);
        foreach ($selected as $item) {
            $key = 'sku:' . $item['sku'];
            $rows[$key] ??= [];
            foreach (['title', 'description'] as $field) {
                if ($item[$field] !== '') {
                    $rows[$key][$field] = $item[$field];
                }
            }
        }
        $csv = Writer::delimited(self::COLUMNS, ',', false);
        foreach ($rows as $key => $row) {
            $csv .= Writer::delimited([substr($key, 4), $row['title'] ?? '', $row['description'] ?? ''], ',', false);
            if (strlen($csv) > Supplement::MAX_BYTES) {
                throw new LocalizedException(__('The selected approvals exceed the 2 MiB optimized copy limit.'));
            }
        }
        $definition['supplement_copy_data'] = $csv;
        return Supplement::normalize($definition);
    }
}
