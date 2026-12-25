<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Listing;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Listing\Allegro;
use KramKit\ProductFeed\Model\Marketplace\Allegro as Marketplace;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

class AllegroTest extends TestCase
{
    private const BASE = 'https://api.allegro.pl.allegrosandbox.pl';
    private const PRODUCT = '12345678-1234-4123-a123-123456789123';
    private const OPERATION = '82345678-1234-4123-a123-123456789123';
    private const SKU = 'COAT/ÉU-007';
    private array $history = [];

    protected function setUp(): void
    {
        putenv('TEST_ALLEGRO_LISTING_TOKEN=fixture-allegro-token');
    }

    protected function tearDown(): void
    {
        putenv('TEST_ALLEGRO_LISTING_TOKEN');
    }

    public function testCatalogMatchDraftAndAsyncActivationRequireSeparateReads(): void
    {
        $path = '/sale/product-offers/1000';
        $provider = $this->provider(
            $this->seller(), $this->emptyOffers(), $this->catalog(), $this->emptyOffers(), $this->json(['id' => '1000'], 201),
            $this->seller(), $this->offer('INACTIVE'),
            $this->seller(), $this->offer('INACTIVE'), new Response(202, ['Location' => self::BASE . $path . '/operations/' . self::OPERATION]),
            $this->seller(), new Response(202),
            $this->seller(), new Response(303, ['Location' => self::BASE . $path]), $this->offer('ACTIVE')
        );
        $settings = $this->settings();
        $plan = $provider->plan($settings, $this->row());
        self::assertSame([], $this->history);
        self::assertSame('12.00 PLN', $plan['price']);
        self::assertSame(4, $plan['quantity']);
        self::assertStringNotContainsString('TEST_ALLEGRO_LISTING_TOKEN', json_encode($plan, JSON_THROW_ON_ERROR));

        $draft = $provider->advance($settings, $plan, []);
        self::assertSame('pending', $draft['state']);
        self::assertSame('1000', $draft['receipt']['offer_id']);
        self::assertSame('POST', $this->history[4]['request']->getMethod());
        $sent = json_decode((string)$this->history[4]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['id' => self::PRODUCT], $sent['productSet'][0]['product']);
        self::assertSame(['status' => 'INACTIVE'], $sent['publication']);
        self::assertSame(self::SKU, $sent['external']['id']);
        self::assertSame('application/vnd.allegro.public.v1+json', $this->history[4]['request']->getHeaderLine('Content-Type'));
        self::assertSame('Bearer fixture-allegro-token', $this->history[4]['request']->getHeaderLine('Authorization'));
        self::assertStringContainsString('external.id=COAT%2F%C3%89U-007', (string)$this->history[3]['request']->getUri());

        $ready = $provider->observe($settings, $plan, $draft['receipt']);
        self::assertSame('action_required', $ready['state']);
        $activation = $provider->advance($settings, $plan, $ready['receipt']);
        self::assertSame('pending', $activation['state']);
        self::assertSame(self::OPERATION, $activation['receipt']['operation']);
        self::assertSame('PATCH', $this->history[9]['request']->getMethod());
        self::assertSame('{"publication":{"status":"ACTIVE"}}', (string)$this->history[9]['request']->getBody());
        self::assertSame('pending', $provider->observe($settings, $plan, $activation['receipt'])['state']);
        self::assertSame('active', $provider->observe($settings, $plan, $activation['receipt'])['state']);
        self::assertSame($path, $this->history[14]['request']->getUri()->getPath());
    }

    public function testCreatesInlineCatalogProductOnlyForMissingGtinInEligibleCategory(): void
    {
        $provider = $this->provider(
            $this->seller(), $this->emptyOffers(), $this->json(['products' => []]),
            $this->json(['leaf' => true, 'options' => ['productCreationEnabled' => true]]),
            $this->emptyOffers(), new Response(202, ['Location' => '/sale/product-offers/1000/operations/' . self::OPERATION]),
            $this->seller(), new Response(303, ['Location' => '/sale/product-offers/1000']), $this->offer('INACTIVE')
        );
        $settings = $this->settings();
        $settings['listing'] += ['gtin_parameter_id' => '225693', 'product_parameters' => [['id' => '224017', 'values' => ['MPN-1']]]];
        $plan = $provider->plan($settings, $this->row());
        $created = $provider->advance($settings, $plan, []);
        self::assertSame('pending', $created['state']);
        self::assertNull($created['receipt']['product_id']);
        $body = json_decode((string)$this->history[5]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        $product = $body['productSet'][0]['product'];
        self::assertArrayNotHasKey('id', $product);
        self::assertSame(['id' => '225693', 'values' => ['4009750243800']], $product['parameters'][1]);
        $read = $provider->observe($settings, $plan, $created['receipt']);
        self::assertSame('action_required', $read['state']);
        self::assertSame(self::PRODUCT, $read['receipt']['product_id']);
    }

    public function testConflictsIfSkuAppearsImmediatelyBeforeCreate(): void
    {
        $provider = $this->provider($this->seller(), $this->emptyOffers(), $this->catalog(), $this->offers());
        $settings = $this->settings();
        $res = $provider->advance($settings, $provider->plan($settings, $this->row()), []);
        self::assertSame('conflict', $res['state']);
        self::assertSame('allegro_sku_exists', $res['code']);
        self::assertCount(4, $this->history);
        self::assertSame('GET', $this->history[3]['request']->getMethod());
    }

    public function testInterruptedDraftOwnershipRemainsUnconfirmed(): void
    {
        $provider = $this->provider($this->seller(), $this->offers());
        $settings = $this->settings();
        $plan = $provider->plan($settings, $this->row());
        $observation = $provider->observe($settings, $plan, ['interrupted' => true]);
        self::assertSame('unconfirmed', $observation['state']);
        self::assertSame('allegro_unowned_offer_found', $observation['code']);
        self::assertArrayNotHasKey('offer_id', $observation['receipt']);
    }

    private function settings(): array
    {
        return ['environment' => 'sandbox', 'marketplace' => 'allegro-pl', 'account' => '100',
            'token_env' => 'TEST_ALLEGRO_LISTING_TOKEN', 'listing' => [
                'shipping_rates_id' => self::PRODUCT,
                'location' => ['countryCode' => 'PL', 'postCode' => '00-001', 'city' => 'Warsaw', 'province' => 'MAZOWIECKIE'],
                'offer_parameters' => [['id' => '11323', 'valuesIds' => ['11323_1']]],
            ]];
    }

    private function row(): array
    {
        return ['id' => self::SKU, 'title' => 'Example winter coat', 'description' => 'Coat & single pocket',
            'image_link' => 'https://store.example.test/coat.jpg', 'condition' => 'new', 'price' => '18.00 PLN',
            'sale_price' => '12.00 PLN', 'quantity' => '4', 'availability' => 'in_stock',
            'gtin' => '4009750243800', 'category_id' => '257931'];
    }

    private function seller(): Response
    {
        return $this->json(['id' => '100', 'baseMarketplace' => ['id' => 'allegro-pl']]);
    }

    private function emptyOffers(): Response
    {
        return $this->json(['offers' => [], 'totalCount' => 0]);
    }

    private function offers(): Response
    {
        return $this->json(['offers' => [['id' => '999', 'external' => ['id' => self::SKU]]], 'totalCount' => 1]);
    }

    private function catalog(): Response
    {
        return $this->json(['products' => [['id' => self::PRODUCT, 'category' => ['id' => '257931']]]]);
    }

    private function offer(string $status): Response
    {
        return $this->json([
            'id' => '1000', 'external' => ['id' => self::SKU], 'category' => ['id' => '257931'],
            'productSet' => [['product' => ['id' => self::PRODUCT, 'parameters' => [['id' => '225693', 'values' => ['4009750243800']]]]]],
            'publication' => ['status' => $status, 'marketplaces' => ['base' => ['id' => 'allegro-pl']]],
            'sellingMode' => ['format' => 'BUY_NOW', 'price' => ['currency' => 'PLN', 'amount' => '12.00']],
            'stock' => ['available' => 4, 'unit' => 'UNIT'],
            'delivery' => ['shippingRates' => ['id' => self::PRODUCT]],
        ]);
    }

    private function json(array $payload, int $status = 200): Response
    {
        return new Response($status, [], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function provider(Response ...$responses): Allegro
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Allegro(new Marketplace(new Http(new Client(['handler' => $stack]))));
    }
}
