<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

use JsonException;
use Magento\Framework\Exception\LocalizedException;
use stdClass;

final class Layout
{
    public const ZBOZI_NAMESPACE = 'http://www.zbozi.cz/ns/offer/1.0';
    public const CUSTOM_NAMESPACE = 'http://base.google.com/cns/1.0';
    public const GOOGLE_NAMESPACE = 'http://base.google.com/ns/1.0';

    /** Axon splits a single canonical price period into two UTC columns. */
    public static function columns(array $layout): array
    {
        return $layout['axon_dates']
            ? $layout['fields'] + ['sale_price_end' => 'salePriceEndDate']
            : $layout['fields'];
    }

    public static function normalize(string $channel, string $format, string $layout): string
    {
        $preset = Presets::get($channel);
        if ($channel === 'chatgpt' && ($format !== 'jsonl' || trim($layout) !== '')) {
            throw new LocalizedException(__('Choose JSON Lines and clear custom columns for the ChatGPT discovery schema.'));
        }
        if (!isset(Presets::formats()[$format])) {
            throw new LocalizedException(__('Select XML, CSV, TSV, JSON or JSON Lines as the feed format.'));
        }
        if (trim($layout) === '') {
            return '';
        }
        if (strlen($layout) > 20000) {
            throw new LocalizedException(__('Limit the feed layout to 20,000 bytes.'));
        }

        try {
            $definition = json_decode($layout, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LocalizedException(__('Enter the feed layout as a JSON object.'));
        }
        if (!$definition instanceof stdClass || array_diff(array_keys(get_object_vars($definition)), ['fields', 'root', 'item', 'delimiter'])) {
            throw new LocalizedException(__('Use only fields, root, item and delimiter in the feed layout.'));
        }

        $normalized = [];
        if (property_exists($definition, 'delimiter')) {
            if ($format !== 'csv' || !in_array($definition->delimiter, [',', ';', '|'], true)) {
                throw new LocalizedException(__('Choose a comma, semicolon or pipe for CSV files only.'));
            }
            $normalized['delimiter'] = $definition->delimiter;
        }
        foreach (['root', 'item'] as $key) {
            if (property_exists($definition, $key)) {
                if ($format !== 'xml' || !self::isSafeName($definition->$key, true)) {
                    throw new LocalizedException(__('Use a valid XML element name for %1 in an XML layout.', $key));
                }
                $normalized[$key] = $definition->$key;
            }
        }

        if (property_exists($definition, 'fields')) {
            if (!$definition->fields instanceof stdClass || get_object_vars($definition->fields) === []) {
                throw new LocalizedException(__('Choose at least one output field as a JSON name-value pair.'));
            }
            $names = [];
            $fields = get_object_vars($definition->fields);
            foreach ($fields as $source => $name) {
                if (!in_array($source, self::availableFields(), true)) {
                    throw new LocalizedException(__('The output field source %1 is unknown.', $source));
                }
                if (!self::isSafeName($name, $format === 'xml')) {
                    throw new LocalizedException(__('Enter a valid output name for %1.', $source));
                }
                if (isset($names[strtolower($name)])) {
                    throw new LocalizedException(__('Use each output field name only once.'));
                }
                $names[strtolower($name)] = true;
            }

            $omitted = array_diff($preset['required'], array_keys($fields));
            if ($omitted !== []) {
                throw new LocalizedException(__('Include the required output fields %1.', implode(', ', $omitted)));
            }

            if (in_array($preset['base'] ?? $channel, ['meta', 'meta_apparel'], true)
                && array_intersect(['brand', 'gtin', 'mpn'], array_keys($fields)) === []
            ) {
                throw new LocalizedException(__('Include brand, GTIN or manufacturer part number in a Meta retail layout.'));
            }

            $normalized['fields'] = (object)$fields;
        }

        return $normalized === [] ? '' : json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function resolve(string $channel, string $format, string $layout): array
    {
        $preset = Presets::get($channel);
        static $defaults = [];
        if ($layout === '' && isset($defaults[$channel][$format])) {
            return $defaults[$channel][$format];
        }
        // A worker can switch profiles. Keep at most one custom layout per process.
        static $custom;
        if ($layout !== '' && $custom !== null && $custom[0] === $channel
            && $custom[1] === $format && $custom[2] === $layout) {
            return $custom[3];
        }
        $normalized = self::normalize($channel, $format, $layout);
        $definition = $normalized === '' ? [] : json_decode($normalized, true, 4, JSON_THROW_ON_ERROR);
        $style = $preset['xml'];
        if (isset($definition['root']) || isset($definition['item']) || ($style !== 'rss' && $normalized !== '')) {
            $style = 'flat';
        }

        $fields = $definition['fields'] ?? $preset['fields'];
        if ($format === 'csv' && $normalized === '' && in_array($channel, ['google', 'meta'], true)) {
            $fields = array_intersect_key($fields, array_flip(Fields::ORDER));
        }

        $result = [
            'fields' => $fields,
            'root' => $definition['root'] ?? match ($style) {
                'rss' => 'rss',
                'heureka', 'zbozi', 'glami' => 'SHOP',
                'ceneo' => 'offers',
                'skroutz' => 'mywebstore',
                default => $channel === 'klaviyo' ? 'Products' : 'products',
            },
            'item' => $definition['item'] ?? match ($style) {
                'rss' => 'item',
                'heureka', 'zbozi', 'glami' => 'SHOPITEM',
                'ceneo' => 'o',
                default => $channel === 'klaviyo' ? 'Product' : 'product',
            },
            'style' => $style,
            'family' => $preset['family'],
            'axon_dates' => $channel === 'applovin' && $format === 'csv' && $normalized === '',
            'classic_rss' => $style === 'rss' && in_array($channel, ['favi', 'synerise', 'pushwoosh', 'flowbox', 'sailthru', 'goadserver', 'afffast', 'admitad', 'semly'], true),
            'custom_namespace' => $style === 'rss' && $channel === 'synerise',
            'currency' => $preset['currency'],
            'shipping_country' => $format === 'xml' && $normalized === '' ? ($preset['rules']['shipping'] ?? null) : null,
            'delimiter' => $format === 'tsv' ? "\t" : ($definition['delimiter'] ?? ','),
        ];
        if ($layout === '') {
            $defaults[$channel][$format] = $result;
        } else {
            $custom = [$channel, $format, $layout, $result];
        }
        return $result;
    }

    public static function availableFields(): array
    {
        static $fields;
        return $fields ??= array_merge(Fields::ORDER, Presets::extraFields());
    }

    private static function isSafeName(mixed $name, bool $xml): bool
    {
        if (!is_string($name)) {
            return false;
        }
        if ($xml) {
            return preg_match('/\A(?!xml)[a-z_][a-z0-9_.-]{0,79}\z/i', $name) === 1;
        }

        return preg_match('/\A[a-z_][a-z0-9_. -]{0,79}\z/i', $name) === 1 && trim($name) === $name;
    }
}
