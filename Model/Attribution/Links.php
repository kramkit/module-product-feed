<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Closure;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class Links
{
    public const PARAMETER = 'kk_feed';

    public function __construct(private readonly Config $config, private readonly StoreManagerInterface $stores)
    {
    }

    /** The callback decorates a landing URL using the original catalog SKU and product ID. */
    public function forProfile(int $profileId, array $definition): ?Closure
    {
        $store = (int)($definition['store_id'] ?? 0);
        if ($profileId < 1 || empty($definition['attribution_enabled']) || $this->config->store($store) === null) {
            return null;
        }
        $origin = $this->storeOrigin($store);
        $key = $this->config->key();
        if ($origin === null || $key === null) {
            return null;
        }

        return static function (string $url, string $sku, int $productId) use ($origin, $key, $profileId, $store): string {
            if ($productId < 1 || !self::validSku($sku) || self::origin($url) !== $origin) {
                return $url;
            }
            [$target, $fragment] = array_pad(explode('#', $url, 2), 2, null);
            [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
            $params = array_filter(explode('&', $query), static function (string $parameter): bool {
                $name = urldecode(explode('=', $parameter, 2)[0]);
                return $parameter !== '' && $name !== self::PARAMETER && !str_starts_with($name, self::PARAMETER . '[');
            });
            $payload = self::encode(json_encode([$profileId, $store, $productId, $sku], JSON_THROW_ON_ERROR));
            $params[] = self::PARAMETER . '=' . $payload . '.' . self::signature($payload, $key);
            return $path . '?' . implode('&', $params) . ($fragment === null ? '' : '#' . $fragment);
        };
    }

    public function verify(string $token, int $store): ?array
    {
        $key = $this->config->key();
        if ($key === null || $this->config->store($store) === null
            || !preg_match('/\A([A-Za-z0-9_-]{1,600})\.([A-Za-z0-9_-]{43})\z/', $token, $parts)
            || !hash_equals(self::signature($parts[1], $key), $parts[2])) {
            return null;
        }
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claim = $payload === false ? null : json_decode($payload, true, 3);
        if (!is_array($claim) || !array_is_list($claim) || count($claim) !== 4) {
            return null;
        }
        [$profileId, $storeId, $productId, $sku] = $claim;
        if ($storeId !== $store || !is_int($profileId) || $profileId < 1 || !is_int($productId) || $productId < 1
            || !is_string($sku) || !self::validSku($sku)) {
            return null;
        }
        return ['profile_id' => $profileId, 'product_id' => $productId, 'sku' => $sku];
    }

    public function storeOrigin(int $store): ?string
    {
        /** @var \Magento\Store\Model\Store $view */
        $view = $this->stores->getStore($store);
        return self::origin($view->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
    }

    private static function validSku(string $sku): bool
    {
        return $sku !== '' && mb_check_encoding($sku, 'UTF-8') && mb_strlen($sku, 'UTF-8') <= 64
            && preg_match('/\p{C}/u', $sku) === 0;
    }

    private static function origin(string $url): ?string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $port = $parts['port'] ?? 443;
        return 'https://' . strtolower($parts['host']) . ($port === 443 ? '' : ':' . $port);
    }

    private static function signature(string $payload, string $key): string
    {
        return self::encode(hash_hmac('sha256', 'kramkit-feed-attribution:v1:' . $payload, $key, true));
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
