<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

/** Compare the same mapped offer values against each preset without writing any feed. */
final class Library
{
    public static function catalog(): array
    {
        $presets = Presets::all();
        $entries = $destinations = $direct = [];
        foreach ($presets as $code => $preset) {
            $destination = self::destination($code, $preset);
            if ($destination !== null) {
                $destinations[$destination] = true;
                if (self::scope($code, $preset) === 'channel' && $preset['direct_formats']) {
                    $direct[$destination] = $preset['kind'];
                }
            }
            $entries[$code] = [
                'destination' => $destination, 'kind' => $preset['kind'] ?? null,
                'source' => $preset['source'] ?? null, 'schema' => $preset['schema'] ?? null,
                'rules' => $preset['rules'] ?? [],
                'label' => $preset['label'], 'description' => $preset['description'],
                'support' => $preset['support'], 'format' => $preset['format'],
                'direct_formats' => $preset['direct_formats'], 'scope' => self::scope($code, $preset),
                'currency' => $preset['currency'] ?: null, 'required' => $preset['required'],
                'columns' => Layout::columns(Layout::resolve($code, $preset['format'], '')),
            ];
        }
        return ['count' => count($entries), 'destinations' => count($destinations),
            'direct_destinations' => count($direct), 'direct_by_kind' => array_count_values($direct),
            'commerce_kinds' => Destinations::COMMERCE,
            'commerce_destinations' => count(array_intersect($direct, Destinations::COMMERCE)),
            'by_support' => array_count_values(array_column($entries, 'support')),
            'by_scope' => array_count_values(array_column($entries, 'scope')), 'templates' => $entries];
    }

    /** Keep alternate primary files discoverable without double-counting a service. */
    public static function destinations(string $code = ''): array
    {
        $services = [];
        foreach (self::catalog()['templates'] as $key => $entry) {
            $id = $entry['destination'];
            if ($entry['scope'] !== 'channel' || !$entry['direct_formats'] || ($code !== '' && $id !== $code)) {
                continue;
            }
            if (!isset($services[$id])) {
                $services[$id] = ['template' => $key, 'kind' => $entry['kind'], 'layouts' => []];
            }
            $services[$id]['layouts'][$key] = $entry;
        }
        if ($code !== '' && !$services) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Unknown direct destination. Run kramkit:feed destinations to see the available codes.'));
        }
        ksort($services);
        return ['count' => count($services), 'destinations' => $services];
    }

    /** Fold regional files, partner handoffs and purpose-specific variants into one destination. */
    public static function destination(string $code, array $preset): ?string
    {
        if ($preset['support'] === 'custom') {
            return null;
        }
        if (isset($preset['destination'])) {
            return $preset['destination'];
        }
        if (isset($preset['base'])) {
            return $preset['base'];
        }
        if (isset($preset['supplemental'])) {
            return 'google';
        }
        return match ($code) {
            'google_apparel', 'google_unit_pricing', 'google_certification', 'google_labels',
            'google_regional_inventory', 'google_local_inventory' => 'google',
            'meta_apparel', 'meta_localization' => 'meta',
            'microsoft_apparel' => 'microsoft',
            'tiktok_video' => 'tiktok',
            'pinterest_country', 'pinterest_language' => 'pinterest',
            'amazon_offer', 'amazon_fba' => 'amazon',
            'ebay_inventory' => 'ebay',
            'idealo_unit_pricing' => 'idealo',
            'ceneo_books' => 'ceneo',
            'heureka_sk', 'heureka_books' => 'heureka',
            'bol_content' => 'bol',
            'kaufland_content' => 'kaufland',
            'allegro_content' => 'allegro',
            'skroutz_apparel' => 'skroutz',
            'impact_google' => 'impact',
            default => $code,
        };
    }

    public static function scope(string $code, array $preset): string
    {
        if ($preset['support'] !== 'direct') {
            return $preset['support'];
        }
        if (isset($preset['supplemental']) || in_array($code, ['google_labels', 'google_regional_inventory', 'google_local_inventory'], true)) {
            return 'supplemental';
        }
        return isset($preset['base']) ? 'collection' : 'channel';
    }

    public static function compare(array $items, bool $needsConfirmation): array
    {
        $offers = array_filter($items, static fn(array $item): bool =>
            in_array($item['status'], ['eligible', 'rejected'], true) && !empty($item['row']));
        $auditor = new Auditor();
        $result = [];
        foreach (Presets::all() as $code => $preset) {
            $passing = $warnings = 0;
            $gaps = $seen = [];
            $format = $preset['format'];
            $fields = Layout::resolve($code, $format, '')['fields'];
            $groups = $code === 'chatgpt' || ($preset['purpose'] ?? '') === 'grouped' ? new Discovery() : null;
            foreach ($offers as $item) {
                $row = $item['row'];
                $errors = [];
                foreach ($auditor->inspect($row, $code, '', $format) as $issue) {
                    if ($issue['severity'] === 'error') {
                        $errors[$issue['field']] = $issue['message'];
                    } else {
                        ++$warnings;
                    }
                }
                if ($code === 'google_local_inventory' && !empty($item['website_stock'])) {
                    $errors['availability'] = (string)__('Map a location-specific stock status.');
                }
                $foldedId = $code === 'easyplatform' && is_string($row['id'] ?? null) ? 'i' . strtolower($row['id']) : null;
                if ($foldedId !== null && isset($seen[$foldedId])) {
                    $errors['id'] = (string)__('Another sample offer uses this ID when case is ignored.');
                }
                $gtin = isset($fields['gtin']) ? ($row['gtin'] ?? '') : '';
                $barcode = str_pad($gtin, 14, '0', STR_PAD_LEFT);
                if ($gtin !== '' && isset($seen[$barcode])) {
                    $errors['gtin'] = (string)__('Another sample offer uses this GTIN.');
                }
                if (!$errors && $groups) {
                    foreach ($groups->inspectGroup(array_intersect_key($row, $fields), null, $code) as $issue) {
                        $errors[$issue['field']] = $issue['message'];
                    }
                }
                foreach ($errors as $field => $message) {
                    $gaps[$field] ??= ['count' => 0, 'message' => $message];
                    ++$gaps[$field]['count'];
                }
                if (!$errors) {
                    ++$passing;
                    if ($foldedId !== null) {
                        $seen[$foldedId] = true;
                    }
                    if ($gtin !== '') {
                        $seen[$barcode] = true;
                    }
                }
            }
            uasort($gaps, static fn(array $a, array $b) => $b['count'] <=> $a['count']);
            $result[$code] = [
                'passing' => $passing, 'warnings' => $warnings, 'gaps' => $gaps,
                'confirm_condition' => $needsConfirmation && isset($fields['condition']),
            ];
        }
        return ['offers' => count($offers), 'templates' => $result];
    }
}
