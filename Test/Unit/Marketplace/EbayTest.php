<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Marketplace;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Marketplace\Ebay;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

final class EbayTest extends TestCase
{
    private const SETTINGS = ['account' => 'demo', 'token_env' => 'FEED_TEST_EBAY_TOKEN',
        'environment' => 'sandbox', 'marketplace' => 'EBAY_DE'];
    private const ROW = ['id' => 'JK+1', 'price' => '15.00 EUR', 'sale_price' => '13.25 EUR',
        'quantity' => '4', 'marketplace_id' => '45123'];
    private const LISTING = ['sku' => 'JK+1', 'marketplaceId' => 'EBAY_DE', 'offerId' => '45123',
        'status' => 'PUBLISHED', 'format' => 'FIXED_PRICE', 'availableQuantity' => 1,
        'pricingSummary' => ['price' => ['value' => '15.00', 'currency' => 'EUR']]];
    private const CAPACITY = ['sku' => 'JK+1', 'availability' => ['shipToLocationAvailability' => ['quantity' => 8]]];
    private array $history = [];

    protected function setUp(): void
    {
        putenv('FEED_TEST_EBAY_TOKEN=fixture-token');
    }

    protected function tearDown(): void
    {
        putenv('FEED_TEST_EBAY_TOKEN');
    }

    private function client(array ...$data): Ebay
    {
        $responses = array_map(static fn(array $body) => new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)), $data);
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Ebay(new Http(new Client(['handler' => $stack])));
    }

    public function testUsesOnlyTheOffersAllocationAndComparesTheDiscountedPrice(): void
    {
        $fresh = ['pricingSummary' => ['price' => ['value' => '13.25', 'currency' => 'EUR']], 'availableQuantity' => 4] + self::LISTING;
        $connector = $this->client(self::LISTING, self::CAPACITY,
            ['responses' => [['offerId' => '45123', 'sku' => 'JK+1', 'statusCode' => 200]]],
            $fresh, self::CAPACITY, $fresh, self::CAPACITY);
        $plan = $connector->plan(self::SETTINGS, self::ROW);
        self::assertSame([], $this->history);
        self::assertSame('13.25 EUR', $plan['price']);
        self::assertNull($connector->apply(self::SETTINGS, $plan));
        self::assertStringEndsWith('inventory_item/JK%2B1', (string)$this->history[1]['request']->getUri());
        $request = $this->history[2]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.sandbox.ebay.com/sell/inventory/v1/bulk_update_price_quantity', (string)$request->getUri());
        self::assertSame(['requests' => [['sku' => 'JK+1', 'offers' => [[
            'offerId' => '45123', 'availableQuantity' => 4, 'price' => ['value' => '13.25', 'currency' => 'EUR'],
        ]]]]], json_decode((string)$request->getBody(), true, 16, JSON_THROW_ON_ERROR));
        self::assertTrue($connector->observe(self::SETTINGS, $plan)['matched']);
        $connector->apply(self::SETTINGS, $plan);
        self::assertCount(7, $this->history);
    }

    public function testRejectsWrongSkuDraftInsufficientInventoryAndNestedFailures(): void
    {
        foreach ([
            [['sku' => 'other'] + self::LISTING],
            [['status' => 'UNPUBLISHED'] + self::LISTING],
            [self::LISTING, ['availability' => ['shipToLocationAvailability' => ['quantity' => 3]]] + self::CAPACITY],
            [self::LISTING, self::CAPACITY, ['responses' => [['offerId' => '45123', 'sku' => 'JK+1', 'statusCode' => 400]]]],
            [self::LISTING, self::CAPACITY, ['responses' => [['offerId' => '45124', 'sku' => 'JK+1', 'statusCode' => 200]]]],
        ] as $responses) {
            $this->history = [];
            $client = $this->client(...$responses);
            try {
                $client->apply(self::SETTINGS, $client->plan(self::SETTINGS, self::ROW));
                self::fail('An invalid eBay update passed.');
            } catch (Failure $failure) {
                self::assertStringStartsWith('ebay_', $failure->reason);
                self::assertCount(count($responses), $this->history);
            }
        }
    }

    public function testRejectsWrongCurrencyInvalidOfferAndRoundingBeforeRequests(): void
    {
        $client = $this->client();
        foreach ([['price' => '15 USD'], ['quantity' => '2.5'], ['marketplace_id' => '0'],
            ['sale_price' => '16 EUR'], ['price' => '15.123 EUR']] as $overrides) {
            try {
                $client->plan(self::SETTINGS, $overrides + self::ROW);
                self::fail('Invalid commercial data passed.');
            } catch (Failure $failure) {
                self::assertNotSame('', $failure->reason);
            }
        }
        self::assertSame([], $this->history);
    }
}
