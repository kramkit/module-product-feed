<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use KramKit\ProductFeed\Model\Builder\Rules;
use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\AuditedRow;
use KramKit\ProductFeed\Model\Publication\Buffer;
use KramKit\ProductFeed\Model\Publication\Quality;
use KramKit\ProductFeed\Model\Campaign\Campaign;
use KramKit\ProductFeed\Model\Enrichment\Supplement;

class Analysis
{
    public function __construct(
        private readonly Offer $offer,
        private readonly Auditor $auditor,
        private readonly Definition $definition
    ) {
    }

    /** Keep examples bounded. Only compact deduplication keys survive each catalog batch. */
    public function inspect(
        iterable $products,
        array $d,
        callable $consume,
        bool $preview = false,
        bool $includeFiltered = false,
        ?Buffer $buffer = null
    ): array {
        $tag = $d['_link_decorator'] ?? null;
        $allocation = $d['_allocation'] ?? null;
        unset($d['_link_decorator'], $d['_allocation']);
        if ($buffer && !empty($d['attribution_enabled']) && !$tag instanceof \Closure) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Missing product link attribution configuration.'));
        }
        $counts = array_fill_keys(['scanned', 'filtered', 'parents', 'rejected', 'eligible', 'warnings', 'errors'], 0);
        $counts += ['variants' => 0, 'in_stock' => 0, 'out_of_stock' => 0];
        $codes = $samples = $seen = $examples = $variantLinks = [];
        $grouped = (Channel\Presets::get($d['channel'])['purpose'] ?? '') === 'grouped';
        $discovery = $d['channel'] === 'chatgpt' || $grouped ? new Channel\Discovery() : null;
        $selected = Channel\Layout::resolve($d['channel'], $d['format'], $d['layout'])['fields'];
        $api = Channel\Presets::get($d['channel'])['support'] === 'api';
        $repair = !empty($d['repair_enabled']) ? new Enrichment\Repair() : null;
        if ($repair) {
            $counts += ['repaired_offers' => 0, 'rescued_offers' => 0];
        }
        $quality = new Quality($d);
        $campaign = new Campaign($d);
        $supplement = new Supplement($d);
        $rules = new Rules();
        $prepared = $rules->prepare($d['rules'] ?? '');
        $axes = [];
        $values = $this->definition->values($d['value_map']);
        $categoryMap = $this->definition->categories($d['category_map']);
        foreach ($products as $p) {
            ++$counts['scanned'];
            $issues = $p['issues'];
            $row = [];
            $audited = null;
            $filter = $this->offer->filter($p, $d);
            if ($filter === null && !empty($d['listing_source']) && !isset($p['_listing_id'])) {
                $filter = 'listing_not_active';
            }
            if ($filter === null && $p['type'] !== 'configurable') {
                $row = $this->offer->map($p, $d['mapping'], $categoryMap, $values);
                if ($d['gallery_limit'] && empty($row['additional_image_link']) && !empty($p['gallery'])) {
                    $row['additional_image_link'] = implode(',', $p['gallery']);
                }
                $row = $supplement->apply($row);
                if (!$rules->matches($prepared, $p, $row)) {
                    $filter = 'rule_filter';
                }
            }
            if ($filter !== null) {
                $status = 'filtered';
                ++$counts['filtered'];
                $issues = $filter === 'hidden_standalone' ? $issues : [];
                $issues[] = [
                    'severity' => 'info', 'code' => $filter, 'field' => 'scope',
                    'message' => $this->exclusion($filter),
                ];
            } elseif ($p['type'] === 'configurable') {
                $status = 'parent';
                ++$counts['parents'];
                if ($p['child_count'] < 1 && !in_array('no_children', array_column($issues, 'code'), true)) {
                    $issues[] = [
                        'severity' => 'error', 'code' => 'no_children', 'field' => 'item_group_id',
                        'message' => (string)__('Assign at least one enabled variant on this website.'),
                    ];
                }
            } else {
                $row = $campaign->apply($rules->transform($prepared, $p, $row));
                if (!empty($d['listing_source']) && isset($selected['marketplace_id'])) {
                    $row['marketplace_id'] = $p['_listing_id'];
                }
                if ($tag && isset($selected['link']) && $row['link'] !== '') {
                    $tracked = $tag($row['link'], $p['sku'], (int)$p['entity_id']);
                    if ($tracked === $row['link']) {
                        $issues[] = ['severity' => 'error', 'code' => 'untracked_destination', 'field' => 'link',
                            'message' => (string)__('Use a product URL on the configured HTTPS storefront.')];
                    }
                    $row['link'] = $tracked;
                }
                if ($api && !empty($d['limit_to_salable'])) {
                    $cap = Marketplace\Offer::quantity($row['quantity'] ?? null);
                    $limited = $allocation && $cap !== null ? $allocation($p['sku'], $cap) : null;
                    if ($limited === null || $p['sku'] !== $row['id']) {
                        $issues[] = ['severity' => 'error', 'code' => 'allocation_unavailable', 'field' => 'quantity',
                            'message' => (string)__('Verify the seller SKU, quantity cap and managed website stock threshold.')];
                    } else {
                        $row['quantity'] = (string)($p['salable'] === false ? 0 : $limited);
                        if ((int)$row['quantity'] < $cap) {
                            $issues[] = ['severity' => 'info', 'code' => 'limited_to_salable', 'field' => 'quantity',
                                'message' => (string)__('Reduced the marketplace allocation to the available whole units.')];
                        }
                    }
                }
                if ($api && (!is_bool($p['salable'])
                    || $row['availability'] !== ($p['salable'] ? 'in_stock' : 'out_of_stock'))) {
                    $issues[] = ['severity' => 'error', 'code' => 'unsafe_stock_override', 'field' => 'availability',
                        'message' => (string)__('Marketplace updates require the original Magento availability.')];
                }
                $audited = AuditedRow::check($this->auditor, $row, $d['channel'], $d['format'], $d['layout']);
                $findings = $audited->findings;
                $rescued = false;
                if ($repair && $findings && ($changes = $repair->apply($row, $p, $d['channel'], $findings))) {
                    ++$counts['repaired_offers'];
                    $rescued = in_array('error', array_column($findings, 'severity'), true);
                    $issues = array_merge($issues, $changes);
                    $audited = AuditedRow::check($this->auditor, $row, $d['channel'], $d['format'], $d['layout']);
                    $findings = $audited->findings;
                }
                $issues = array_merge($issues, $findings);
                if ($d['identifier_policy'] === 'require' && empty($row['gtin'])
                    && (empty($row['brand']) || empty($row['mpn']))) {
                    $issues[] = [
                        'severity' => 'error', 'code' => 'identifiers_required', 'field' => 'gtin',
                        'message' => (string)__('This profile requires a GTIN or a brand and manufacturer part number.'),
                    ];
                }
                if ($p['image_link'] === '' && $row['image_link'] !== '') {
                    $issues[] = [
                        'severity' => 'warning', 'code' => 'parent_image', 'field' => 'image_link',
                        'message' => (string)__('Check that the parent image depicts this variant.'),
                    ];
                }
                foreach ($p['variant_options'] as $axis => $label) {
                    $represented = false;
                    foreach (['color', 'size', 'material', 'pattern', 'gender', 'age_group'] as $field) {
                        if (
                            (!$discovery || isset($selected[$field]))
                            && in_array($axis, explode('|', $d['mapping'][$field]), true)
                            && mb_strtolower($row[$field]) === mb_strtolower($values[$field][$label] ?? $label)
                        ) {
                            $represented = true;
                            break;
                        }
                    }
                    if (!$represented) {
                        $axes[$axis] = ($axes[$axis] ?? 0) + 1;
                        $issues[] = [
                            'severity' => $discovery ? 'error' : 'warning', 'code' => 'unmapped_variant_axis', 'field' => $axis,
                            'message' => (string)__('Map the variant option for %1.', $axis),
                        ];
                    }
                }
                $variant = $p['parent_sku'] !== '';
                $linkKey = $variant ? 'v' . hash('sha256', $p['link']) : '';
                $previous = $variant ? ($buffer?->first($linkKey) ?? ($variantLinks[$linkKey] ?? 0)) : 0;
                if ($previous) {
                    $issues[] = [
                        'severity' => 'error', 'code' => 'duplicate_variant', 'field' => 'item_group_id',
                        'message' => (string)__('Product ID %1 already uses this selection.', $previous),
                    ];
                }
                $foldedId = null;
                if ($d['channel'] === 'easyplatform' && is_string($row['id'] ?? null)) {
                    $foldedId = 'i' . strtolower($row['id']);
                    $owner = $buffer?->first($foldedId) ?? ($seen[$foldedId] ?? 0);
                    if ($owner) {
                        $issues[] = [
                            'severity' => 'error', 'code' => 'duplicate_catalog_id', 'field' => 'id',
                            'message' => (string)__('Product ID %1 already uses this ID when case is ignored.', $owner),
                        ];
                    }
                }
                $key = null;
                $gtin = isset($selected['gtin']) ? $row['gtin'] : '';
                if ($gtin !== '' && preg_match('/^\d{8,14}$/D', $gtin)) {
                    $key = str_pad($gtin, 14, '0', STR_PAD_LEFT);
                    $duplicate = $buffer?->first($key) ?? ($seen[$key] ?? 0);
                    if ($duplicate) {
                        $issues[] = [
                            'severity' => 'error', 'code' => 'duplicate_gtin', 'field' => 'gtin',
                            'message' => (string)__('Verify the GTIN. Product ID %1 already uses it.', $duplicate),
                        ];
                    }
                }
                if ($discovery && $variant && !in_array('error', array_column($issues, 'severity'), true)) {
                    $issues = array_merge($issues, $discovery->inspectGroup(array_intersect_key($row, $selected), $buffer, $d['channel']));
                }
                $quality->observe($row, $issues, $audited->valid);
                $status = in_array('error', array_column($issues, 'severity'), true) ? 'rejected' : 'eligible';
                ++$counts[$status];
                if ($status === 'eligible') {
                    if ($rescued) {
                        ++$counts['rescued_offers'];
                    }
                    if ($foldedId !== null) {
                        if ($buffer) {
                            $buffer->claim($foldedId, (int)$p['entity_id']);
                        } else {
                            $seen[$foldedId] = (int)$p['entity_id'];
                        }
                    }
                    if ($key !== null) {
                        if ($buffer) {
                            $buffer->claim($key, (int)$p['entity_id']);
                        } else {
                            $seen[$key] = (int)$p['entity_id'];
                        }
                    }
                    if (in_array($row['availability'], ['in_stock', 'out_of_stock'], true)) {
                        ++$counts[$row['availability']];
                    }
                    if ($variant) {
                        ++$counts['variants'];
                        if ($buffer) {
                            $buffer->claim($linkKey, (int)$p['entity_id']);
                        } else {
                            $variantLinks[$linkKey] = (int)$p['entity_id'];
                        }
                    }
                }
            }
            foreach ($issues as $issue) {
                $code = $issue['code'];
                $codes[$code] = ($codes[$code] ?? 0) + 1;
                if (!isset($examples[$code])) {
                    $examples[$code] = [
                        'entity_id' => (int)$p['entity_id'], 'sku' => $p['sku'],
                        'field' => $issue['field'], 'message' => $issue['message'], 'severity' => $issue['severity'],
                    ];
                }
                if ($issue['severity'] !== 'info') {
                    ++$counts[$issue['severity'] . 's'];
                }
            }
            $item = [
                'entity_id' => (int)$p['entity_id'], 'sku' => $p['sku'], 'status' => $status,
                'row' => $row, 'issues' => $issues,
            ];
            if ($preview) {
                $item['variant_options'] = $p['variant_options'];
            }
            if ($buffer && $status === 'eligible') {
                $item['audited'] = $audited;
            }
            $consume($item);
            unset($item['audited']);
            if (
                count($samples) < 12
                && ($includeFiltered || $status !== 'filtered' || $issues[0]['severity'] !== 'info')
                && ($preview || $issues !== [])
            ) {
                if (!$preview) {
                    $item['row'] = [];
                }
                $samples[] = $item;
            }
            if ($preview && $counts['scanned'] >= 50) {
                break;
            }
        }
        arsort($codes);
        $offers = $counts['eligible'] + $counts['rejected'];
        $coverage = $offers ? 100 * $counts['eligible'] / $offers : 0.0;
        $reason = '';
        if (!$counts['eligible']) {
            $reason = (string)__('No eligible offers. Review filters and blocking issues.');
        } elseif ($coverage < $d['min_percent']) {
            $reason = (string)__('Eligible coverage is below the %1% minimum.', $d['min_percent']);
        }
        $coverage = round($coverage, 2);
        $summary = compact('counts', 'codes', 'samples', 'examples', 'coverage', 'reason', 'axes');
        $summary['format'] = $d['format'];
        $summary['campaign_assignment'] = array_intersect_key($d + Campaign::defaults(),
            array_flip(['experiment_key', 'experiment_split', 'experiment_percent']));
        $summary['supplement'] = $supplement->summary();
        return $quality->finish($summary);
    }

    private function exclusion(string $filter): string
    {
        return (string)match ($filter) {
            'hidden_standalone' => __('The item is hidden and has no eligible configurable parent.'),
            'unsupported_type' => __('This composite product type has no single offer.'),
            'standalone_excluded' => __('The profile only includes variants.'),
            'variant_excluded' => __('The profile only includes standalone offers.'),
            'listing_not_active' => __('No verified creation for this seller, store and exact SKU.'),
            'sku_filter' => __('The child and parent SKU do not match the prefix.'),
            'stock_filter' => __('The profile excludes out-of-stock offers.'),
            'category_filter' => __('No assigned category matches this profile.'),
            'price_filter' => __('The offer price is outside the selected range.'),
            default => __('Excluded by a profile filter.'),
        };
    }
}
