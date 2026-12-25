<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Exception\LocalizedException;

final class Options
{
    public static function normalize(string $input): string
    {
        if ($input === '') {
            return '';
        }
        try {
            $data = json_decode($input, false, 20, JSON_THROW_ON_ERROR);
            if (!is_object($data) || array_diff(array_keys((array)$data), ['defaults', 'categories', 'skus'])) {
                throw new Failure('invalid_listing_options');
            }
            foreach ($data as $key => $group) {
                if (!is_object($group)) {
                    throw new Failure('invalid_listing_group');
                }
                if ($key !== 'defaults') {
                    foreach ($group as $id => $record) {
                        if (trim((string)$id) === '' || !is_object($record)) {
                            throw new Failure('invalid_listing_record');
                        }
                    }
                }
            }
            self::validate($data);
            return self::json($data);
        } catch (\JsonException | Failure) {
            throw new LocalizedException(__('Enter listing JSON with defaults, categories or skus objects. Keep credentials in deployment settings.'));
        }
    }

    public static function resolve(array $settings, string $input, array $row): array
    {
        $data = $input !== '' ? json_decode($input, true, 20, JSON_THROW_ON_ERROR) : [];
        $result = $settings['listing'] ?? [];
        foreach ([$data['defaults'] ?? [], $data['categories'][$row['category_id'] ?? ''] ?? [],
            $data['skus'][$row['id']] ?? []] as $layer) {
            $result = self::merge($result, $layer);
        }
        self::validate($result);
        array_walk_recursive($result, static function (&$value) use ($row): void {
            if (!is_string($value)) {
                return;
            }
            if (str_contains($value, '{{') && str_contains((string)preg_replace('/\{\{[a-z][a-z0-9_]*\}\}/', '', $value), '{{')) {
                throw new Failure('invalid_listing_placeholder');
            }
            $value = preg_replace_callback('/\{\{([a-z][a-z0-9_]*)\}\}/', static function (array $match) use ($row): string {
                if (!isset($row[$match[1]]) || trim($row[$match[1]]) === '') {
                    throw new Failure('missing_listing_source_field');
                }
                return $row[$match[1]];
            }, $value);
        });
        self::validate($result);
        $settings['listing'] = $result;
        return $settings;
    }

    /** Replace entire lists so a short override cannot inherit obsolete values. */
    private static function merge(array $base, array $layer): array
    {
        foreach ($layer as $key => $value) {
            $base[$key] = is_array($value) && !array_is_list($value) && is_array($base[$key] ?? null)
                && !array_is_list($base[$key]) ? self::merge($base[$key], $value) : $value;
        }
        return $base;
    }

    public static function validate(mixed $value, int $depth = 0): void
    {
        if ($depth > 28 || is_string($value) && (!mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]|-----BEGIN .*PRIVATE KEY-----/', $value))) {
            throw new Failure('invalid_listing_value');
        }
        if (is_array($value) || is_object($value)) {
            foreach ($value as $key => $next) {
                $key = strtolower((string)preg_replace('/[^a-zA-Z0-9]/', '', (string)$key));
                if (in_array($key, ['token', 'accesstoken', 'refreshtoken', 'authorization', 'apikey', 'password',
                    'clientsecret', 'clientkey', 'privatekey', 'secretkey', 'cookie', 'credentials', 'secret'], true)) {
                    throw new Failure('unsafe_listing_field');
                }
                self::validate($next, $depth + 1);
            }
        }
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_PRESERVE_ZERO_FRACTION);
    }
}
