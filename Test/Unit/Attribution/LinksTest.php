<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Attribution;

use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Attribution\Links;
use Magento\Framework\App\DeploymentConfig;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class LinksTest extends TestCase
{
    public function testSignedLinkKeepsTheStoreCampaignAndVariantSelection(): void
    {
        $links = $this->links();
        $decorate = $links->forProfile(4, ['store_id' => 1, 'attribution_enabled' => 1]);
        self::assertNotNull($decorate);
        $url = 'https://shop.example/products/item?___store=english&utm_campaign=winter&kk_feed=replace#93=4';
        $decorated = $decorate($url, 'Café-XL', 57);
        self::assertStringStartsWith(
            'https://shop.example/products/item?___store=english&utm_campaign=winter&kk_feed=',
            $decorated
        );
        self::assertStringEndsWith('#93=4', $decorated);
        parse_str((string)parse_url($decorated, PHP_URL_QUERY), $params);
        self::assertSame(['profile_id' => 4, 'product_id' => 57, 'sku' => 'Café-XL'], $links->verify($params['kk_feed'], 1));
        self::assertNull($links->verify($params['kk_feed'], 2));
        $damaged = ($params['kk_feed'][0] === 'a' ? 'b' : 'a') . substr($params['kk_feed'], 1);
        self::assertNull($links->verify($damaged, 1));
        self::assertSame($decorated, $decorate($decorated, 'Café-XL', 57));
        self::assertSame('https://outside.example/item', $decorate('https://outside.example/item', 'Café-XL', 57));
        self::assertSame('http://shop.example/item', $decorate('http://shop.example/item', 'Café-XL', 57));
    }

    public function testDeploymentAndProfileOptInAreBothRequired(): void
    {
        self::assertNull($this->links(false)->forProfile(4, ['store_id' => 1, 'attribution_enabled' => 1]));
        self::assertNull($this->links()->forProfile(4, ['store_id' => 1]));
        self::assertNull($this->links()->forProfile(4, ['store_id' => 3, 'attribution_enabled' => 1]));
    }

    private function links(bool $enabled = true): Links
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $settings = ['consent_cookie' => 'marketing', 'consent_value' => 'yes'];
        $deployment->method('get')->willReturnMap([
            [Config::ROOT . '/enabled', null, $enabled],
            [Config::ROOT . '/signing_key', null, str_repeat('a1', 32)],
            [Config::ROOT . '/stores/1', null, $settings],
            [Config::ROOT . '/stores/2', null, $settings],
        ]);
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example/');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return new Links(new Config($deployment), $stores);
    }
}
