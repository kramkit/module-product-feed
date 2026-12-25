<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;

final class Parity
{
    public function compare(array $offer, ?array $page, ?array $image, ?string $tracking): array
    {
        $sku = $offer['id'];
        [$price, $currency] = $this->price($offer);
        $stock = $this->stock($offer['availability'] ?? null);
        $variant = !empty($offer['item_group_id']);
        $expected = ['price' => $price, 'currency' => $currency, 'availability' => $stock];
        $result = [];
        if ($page === null) {
            $result['landing_page'] = ['status' => 'unverified'];
        } else {
            $result['canonical'] = $this->canonical($offer['link'] ?? '', $page['canonical']);
            $result['indexability'] = ['status' => $page['noindex'] ? 'mismatch' : 'pass', 'noindex' => $page['noindex']];
            $selected = $page['selected_skus'] ?: $page['page_skus'];
            $exactSelection = $selected === [$sku];
            if ($variant) {
                $selection = match (true) {
                    $exactSelection => 'static_selection',
                    $page['selected_skus'] !== [] => 'different_static_selection',
                    $page['js_selection_hint'] => 'client_side_selection_possible',
                    default => 'missing_static_selection',
                };
                $result['variant_selection'] = [
                    'status' => match ($selection) {
                        'static_selection' => 'pass',
                        'different_static_selection' => 'mismatch',
                        default => 'unverified',
                    },
                    'evidence' => $selection,
                    'fragment_present' => (string)parse_url($offer['link'] ?? '', PHP_URL_FRAGMENT) !== '',
                    'observed_skus' => $selected,
                ];
                if ($page['configurable'] !== []) {
                    $configured = $page['configurable'];
                    $result['configurable_price'] = $this->values($price, array_column($configured, 'price'), 'price')
                        + ['source' => 'magento_configurable_json'];
                    $matches = array_column($configured, 'link_options_match');
                    if (in_array(true, $matches, true) || in_array(false, $matches, true)) {
                        $result['configurable_link_options'] = [
                            'status' => in_array(false, $matches, true) ? 'mismatch' : 'pass',
                            'source' => 'magento_configurable_json',
                        ];
                    }
                }
            } elseif ($selected !== []) {
                $result['page_identity'] = $this->values($sku, $selected);
            }
            foreach ($expected as $field => $value) {
                $observed = $variant && !$exactSelection ? [] : $page[$field];
                $result['guest_' . $field] = $this->values($value, $observed, $field);
            }
            $schema = $page['json_ld'];
            $result['structured_data'] = [
                'status' => $schema['invalid_scripts'] > 0 ? 'mismatch' : ($schema['offers'] === [] ? 'unverified' : 'pass'),
                'products' => $schema['products'],
                'product_groups' => $schema['groups'],
                'matched_product' => $schema['matched_product'],
                'invalid_json_ld' => $schema['invalid_scripts'],
            ];
            foreach ($expected as $field => $value) {
                $observed = array_column($schema['offers'], $field);
                $result['structured_' . $field] = $this->values($value, $observed, $field);
            }
        }
        $result['image'] = $image ?? ['status' => 'unverified'];
        $result['tracking_id'] = $tracking === null
            ? ['status' => 'unverified', 'expected' => $sku]
            : $this->values($sku, [$tracking]);
        return $result;
    }

    public function image(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return ['status' => 'mismatch', 'reason' => 'No supported raster image dimensions were detected.'];
        }
        return ['status' => 'pass', 'width' => $size[0], 'height' => $size[1], 'mime' => $size['mime']];
    }

    private function values(?string $expected, array $observed, string $field = ''): array
    {
        $observed = array_map(fn($value) => match ($field) {
            'price' => $this->amount($value),
            'currency' => $value === null ? null : strtoupper(trim($value)),
            'availability' => $this->stock($value),
            default => $value,
        }, $observed);
        $observed = array_values(array_unique(array_filter($observed, static fn($value): bool => $value !== null && $value !== '')));
        return [
            'status' => $expected === null || $observed === [] ? 'unverified' : ($observed === [$expected] ? 'pass' : 'mismatch'),
            'expected' => $expected,
            'observed' => $observed,
        ];
    }

    private function canonical(string $landing, array $values): array
    {
        if ($values === [] || $landing === '') {
            return ['status' => 'unverified'];
        }
        try {
            $base = new Uri($landing);
            $page = $this->pageAddress($base);
            $canonical = array_map(function (string $value) use ($base): string {
                if ($value === '') {
                    return '';
                }
                return $this->pageAddress(UriResolver::resolve($base->withQuery('')->withFragment(''), new Uri($value)));
            }, $values);
            return ['status' => $page !== '' && $canonical === [$page] ? 'pass' : 'mismatch', 'observed' => $canonical];
        } catch (InvalidArgumentException) {
            return ['status' => 'mismatch', 'reason' => 'Invalid canonical URL.'];
        }
    }

    private function pageAddress(Uri $uri): string
    {
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '' || $uri->getUserInfo() !== '') {
            return '';
        }
        return (string)$uri->withQuery('')->withFragment('');
    }

    private function price(array $offer): array
    {
        $sale = $offer['sale_price'] ?? '';
        if ($sale !== '' && !empty($offer['sale_price_effective_date'])) {
            $range = explode('/', $offer['sale_price_effective_date']);
            $active = false;
            if (count($range) === 2) {
                try {
                    $now = new DateTimeImmutable('now');
                    $active = $now >= new DateTimeImmutable($range[0]) && $now <= new DateTimeImmutable($range[1]);
                } catch (\Exception) {
                    $active = false;
                }
            }
            if (!$active) {
                $sale = '';
            }
        }
        if (!preg_match('/\A([0-9]+(?:\.[0-9]+)?)\s+([A-Z]{3})\z/', $sale ?: ($offer['price'] ?? ''), $parts)) {
            return [null, null];
        }
        return [$this->amount($parts[1]), $parts[2]];
    }

    private function amount(?string $number): ?string
    {
        if ($number === null || !preg_match('/\A(?:\d+(?:\.\d*)?|\.\d+)\z/', trim($number))) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', trim($number), 2), 2, '');
        return (ltrim($whole, '0') ?: '0') . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
    }

    private function stock(?string $value): ?string
    {
        $value = preg_replace('/[\s_-]/', '', strtolower(basename($value ?? '')));
        return match ($value) {
            'instock', 'limitedavailability', 'onlineonly' => 'in_stock',
            'outofstock', 'soldout', 'discontinued' => 'out_of_stock',
            'preorder', 'presale' => 'preorder',
            'backorder', 'backordered' => 'backorder',
            default => null,
        };
    }
}
