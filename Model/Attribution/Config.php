<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Magento\Framework\App\DeploymentConfig;

class Config
{
    public const ROOT = 'kramkit_feed_attribution';
    public const WINDOW = 30 * 86400;

    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    public function key(): ?string
    {
        $key = $this->deployment->get(self::ROOT . '/signing_key');
        return $this->deployment->get(self::ROOT . '/enabled') === true
            && is_string($key) && preg_match('/\A[0-9a-fA-F]{64}\z/', $key) === 1
            ? hex2bin($key) : null;
    }

    public function store(int $store): ?array
    {
        if ($store < 1 || $this->key() === null) {
            return null;
        }
        $settings = $this->deployment->get(self::ROOT . '/stores/' . $store);
        $cookie = $settings['consent_cookie'] ?? null;
        $value = $settings['consent_value'] ?? null;
        if (!is_string($cookie) || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $cookie)
            || str_starts_with($cookie, '__Host-kramkit-feed-')
            || !is_string($value) || !preg_match('/\A[A-Za-z0-9._~-]{1,80}\z/', $value)) {
            return null;
        }
        return ['cookie' => $cookie, 'value' => $value];
    }
}
