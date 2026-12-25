<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Listing;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Listing\Kaufland;
use KramKit\ProductFeed\Model\Marketplace\Kaufland as Marketplace;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

class KauflandTest extends TestCase
{
    private const EAN = '4009750243800';
    private const SKU = 'COAT/ÉU-007';
    private array $history = [];

    protected function setUp(): void
    {
        putenv('TEST_KF_LISTING_KEY=fixture-kaufland-key');
        putenv('TEST_KF_LISTING_SECRET=fixture-kaufland-secret');
    }

    protected function tearDown(): void
    {
        putenv('TEST_KF_LISTING_KEY');
        putenv('TEST_KF_LISTING_SECRET');
    }

    public function testExistingProductUnitCreateRequiresSeparateLiveRead(): void
    {
        $provider = $this->provider(
            $this->json([]), $this->product(), $this->json(['de']), $this->json([]), $this->unit(true),
            $this->unit(false), $this->unit(true, 1199), $this->unit(true)
        );
        $settings = $this->settings();
        $plan = $provider->plan($settings, $this->row());
        self::assertSame([], $this->history);
        self::assertSame('12.00 EUR', $plan['price']);
        self::assertSame(3, $plan['quantity']);
        $created = $provider->advance($settings, $plan, []);
        self::assertSame('pending', $created['state']);
        self::assertSame('77', $created['receipt']['offer_id']);
        self::assertSame('POST', $this->history[4]['request']->getMethod());
        $sent = json_decode((string)$this->history[4]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(self::SKU, $sent['id_offer']);
        self::assertSame(12, $sent['id_product']);
        self::assertSame(1200, $sent['listing_price']);
        self::assertSame(3, $sent['amount']);
        self::assertSame('pending', $provider->observe($settings, $plan, $created['receipt'])['state']);
        self::assertSame('unconfirmed', $provider->observe($settings, $plan, $created['receipt'])['state']);
        self::assertSame('active', $provider->observe($settings, $plan, $created['receipt'])['state']);
        foreach ($this->history as $entry) {
            $request = $entry['request'];
            $input = implode("\n", [$request->getMethod(), $request->getUri(), $request->getBody(), $request->getHeaderLine('Shop-Timestamp')]);
            self::assertSame('fixture-kaufland-key', $request->getHeaderLine('Shop-Client-Key'));
            self::assertSame(hash_hmac('sha256', $input, 'fixture-kaufland-secret'), $request->getHeaderLine('Shop-Signature'));
        }
    }

    public function testNewProductAcceptsOneMutationAtATimeAndWaitsForValidCatalog(): void
    {
        $provider = $this->provider(
            $this->json([]), new Response(404), new Response(404), $this->json([]),
            $this->json(['update_status' => 'IN_PROGRESS', 'product_ready' => false]),
            $this->json(['update_status' => 'SUCCESS', 'product_ready' => true, 'id_product' => 12]), $this->product(),
            $this->json([]), $this->product(), $this->json(['de']), $this->json([]),
            new Response(201, ['Location' => '/v2/units/77?storefront=de']),
            $this->unit(true)
        );
        $settings = $this->settings();
        $settings['listing'] += ['category' => 'Winter coats', 'product_attributes' => ['material' => ['Cotton']]];
        $plan = $provider->plan($settings, $this->row());
        $submitted = $provider->advance($settings, $plan, []);
        self::assertSame('pending', $submitted['state']);
        self::assertSame('PUT', $this->history[3]['request']->getMethod());
        self::assertSame('/v2/product-data', $this->history[3]['request']->getUri()->getPath());
        self::assertSame('locale=de-DE', $this->history[3]['request']->getUri()->getQuery());
        $product = json_decode((string)$this->history[3]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([self::EAN], $product['ean']);
        self::assertSame(['Cotton'], $product['attributes']['material']);
        self::assertSame(['Example'], $product['attributes']['brand']);
        self::assertSame('pending', $provider->observe($settings, $plan, $submitted['receipt'])['state']);
        $ready = $provider->observe($settings, $plan, $submitted['receipt']);
        self::assertSame('action_required', $ready['state']);
        $created = $provider->advance($settings, $plan, $ready['receipt']);
        self::assertSame('pending', $created['state']);
        self::assertSame('POST', $this->history[11]['request']->getMethod());
        self::assertSame('active', $provider->observe($settings, $plan, $created['receipt'])['state']);
    }

    public function testExistingSellerProductDataOrUnitNeverGetsUpdated(): void
    {
        $provider = $this->provider(
            $this->json([]), new Response(404), $this->json(['update_status' => 'PENDING', 'product_ready' => false]),
            $this->json([]), $this->product(), $this->json(['DE', 'sk']),
            $this->json([['id_unit' => 8, 'id_offer' => self::SKU, 'storefront' => 'SK']])
        );
        $settings = $this->settings();
        $settings['listing']['category'] = 'Winter coats';
        $plan = $provider->plan($settings, $this->row());
        self::assertSame('kaufland_seller_product_data_exists', $provider->advance($settings, $plan, [])['code']);
        self::assertSame('kaufland_sku_exists', $provider->advance($settings, $plan, [])['code']);
        self::assertCount(7, $this->history);
        foreach ($this->history as $entry) {
            self::assertSame('GET', $entry['request']->getMethod());
        }
        self::assertStringContainsString('storefront=sk', $this->history[6]['request']->getUri()->getQuery());
    }

    public function testInterruptedUnitCreationCannotReenableWritesOrAdoptExistingSku(): void
    {
        $provider = $this->provider($this->json([['id_unit' => 8, 'id_offer' => self::SKU]]));
        $settings = $this->settings();
        $plan = $provider->plan($settings, $this->row());
        $receipt = ['product_id' => '12', 'step' => 'product_ready', 'interrupted' => true];
        $result = $provider->observe($settings, $plan, $receipt);
        self::assertSame('unconfirmed', $result['state']);
        self::assertSame('kaufland_unowned_unit_found', $result['code']);
        self::assertArrayNotHasKey('offer_id', $result['receipt']);
        self::assertSame('unconfirmed', $provider->advance($settings, $plan, $receipt)['state']);
        self::assertCount(1, $this->history);
    }

    private function settings(): array
    {
        return ['account' => 'merchant-test', 'environment' => 'playground', 'storefront' => 'de',
            'client_key_env' => 'TEST_KF_LISTING_KEY', 'secret_key_env' => 'TEST_KF_LISTING_SECRET',
            'listing' => ['shipping_group_id' => '2200', 'handling_time' => 2]];
    }

    private function row(): array
    {
        return ['id' => self::SKU, 'title' => 'Example winter coat', 'description' => 'Coat & single pocket',
            'image_link' => 'https://store.example.test/coat.jpg', 'condition' => 'new', 'price' => '18.00 EUR',
            'sale_price' => '12.00 EUR', 'quantity' => '3', 'availability' => 'in_stock', 'gtin' => self::EAN, 'brand' => 'Example'];
    }

    private function product(): Response
    {
        return $this->json(['id_product' => 12, 'storefront' => 'de', 'eans' => [self::EAN], 'is_valid' => true, 'is_blocked' => false]);
    }

    private function unit(bool $live, int $price = 1200): Response
    {
        return $this->json(['id_unit' => 77, 'id_product' => 12, 'id_offer' => self::SKU, 'storefront' => 'DE',
            'is_live' => $live, 'currency' => 'EUR', 'listing_price' => 1200, 'price' => $price,
            'amount' => 3, 'condition' => 'NEW', 'id_shipping_group' => 2200, 'fulfillment_type' => 'fulfilled_by_merchant']);
    }

    private function json(array $data): Response
    {
        return new Response(200, [], json_encode(['data' => $data], JSON_THROW_ON_ERROR));
    }

    private function provider(Response ...$responses): Kaufland
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Kaufland(new Marketplace(new Http(new Client(['handler' => $stack]))));
    }
}
