<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\HTTP\PhpEnvironment\Request;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;

class Consent
{
    public function __construct(
        private readonly Config $config,
        private readonly CookieManagerInterface $cookies,
        private readonly CookieMetadataFactory $metadata
    ) {
    }

    public function allowed(int $store, RequestInterface $request): bool
    {
        $settings = $this->config->store($store);
        return $settings !== null && $request instanceof Request && $request->isSecure()
            && $request->getHeader('Sec-GPC') !== '1' && $request->getHeader('DNT') !== '1'
            && $this->cookies->getCookie($settings['cookie']) === $settings['value'];
    }

    public function visitor(int $store): ?string
    {
        $id = $this->cookies->getCookie($this->name($store));
        return is_string($id) && preg_match('/\A[a-f0-9]{32}\z/', $id) ? $id : null;
    }

    public function remember(int $store, string $visitor): void
    {
        $metadata = $this->metadata->createPublicCookieMetadata()
            ->setPath('/')
            ->setDomain('')
            ->setSecure(true)
            ->setHttpOnly(true)
            ->setSameSite('Lax')
            ->setDuration(Config::WINDOW);
        $this->cookies->setPublicCookie($this->name($store), $visitor, $metadata);
    }

    public function clear(int $store): void
    {
        $metadata = $this->metadata->createPublicCookieMetadata()
            ->setPath('/')
            ->setDomain('')
            ->setSecure(true)
            ->setHttpOnly(true)
            ->setSameSite('Lax');
        $this->cookies->deleteCookie($this->name($store), $metadata);
    }

    private function name(int $store): string
    {
        return '__Host-kramkit-feed-' . $store;
    }
}
