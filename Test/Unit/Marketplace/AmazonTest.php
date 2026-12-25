<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Marketplace;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Marketplace\Amazon;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

class AmazonTest extends TestCase
{
    private const SKU = 'BOX/É+7';
    private const MARKETPLACE = 'ATVPDKIKX0DER';
    private const TOKEN_SETTINGS = ['account' => 'A1SELLER12345', 'token_env' => 'FEED_TEST_AMAZON_TOKEN'];
    private const ENV = [
        'FEED_TEST_AMAZON_TOKEN' => 'offline-token',
        'FEED_TEST_AMAZON_ID' => 'offline-client',
        'FEED_TEST_AMAZON_SECRET' => 'offline-secret',
        'FEED_TEST_AMAZON_REFRESH' => 'offline-refresh',
    ];

    private array $history = [];
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testRefreshPatchAndLiveReadbackCheckBothValues(): void
    {
        $settings = [
            'account' => 'A1SELLER12345',
            'client_id_env' => 'FEED_TEST_AMAZON_ID',
            'client_secret_env' => 'FEED_TEST_AMAZON_SECRET',
            'refresh_token_env' => 'FEED_TEST_AMAZON_REFRESH',
        ];
        $issuedToken = bin2hex(random_bytes(16));
        $adapter = $this->adapter(
            $this->json(['access_token' => $issuedToken, 'expires_in' => 3600]),
            $this->json($this->listing('14.00', 3)),
            $this->json(['sku' => self::SKU, 'status' => 'ACCEPTED', 'submissionId' => 'offline-receipt', 'issues' => []]),
            $this->json($this->listing('14.00', 0)),
            $this->json($this->listing('12.34', 0)),
        );
        $plan = $adapter->plan($settings, $this->offer());
        self::assertSame([], $this->history);
        self::assertSame('12.34 USD', $plan['price']);
        self::assertSame(0, $plan['quantity']);
        self::assertStringNotContainsString('offline', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertNull($adapter->apply($settings, $plan));
        self::assertSame(['matched' => false, 'price' => '14.00 USD', 'quantity' => 0], $adapter->observe($settings, $plan));
        self::assertSame(['matched' => true, 'price' => '12.34 USD', 'quantity' => 0], $adapter->observe($settings, $plan));

        $auth = $this->history[0]['request'];
        self::assertSame('https://api.amazon.com/auth/o2/token', (string)$auth->getUri());
        parse_str((string)$auth->getBody(), $form);
        self::assertSame('refresh_token', $form['grant_type']);
        self::assertSame('offline-refresh', $form['refresh_token']);
        self::assertSame('offline-client', $form['client_id']);
        self::assertSame('offline-secret', $form['client_secret']);
        $preflight = $this->history[1]['request'];
        $patch = $this->history[2]['request'];
        $readback = $this->history[3]['request'];
        self::assertSame('GET', $preflight->getMethod());
        self::assertSame('PATCH', $patch->getMethod());
        self::assertSame('sellingpartnerapi-na.amazon.com', $patch->getUri()->getHost());
        self::assertSame('/listings/2021-08-01/items/A1SELLER12345/BOX%2F%C3%89%2B7', $patch->getUri()->getPath());
        self::assertSame($issuedToken, $patch->getHeaderLine('x-amz-access-token'));
        self::assertSame('', $patch->getHeaderLine('Authorization'));
        self::assertMatchesRegularExpression('/^\d{8}T\d{6}Z$/D', $patch->getHeaderLine('x-amz-date'));
        self::assertStringContainsString('Language=PHP/', $patch->getHeaderLine('User-Agent'));
        parse_str($readback->getUri()->getQuery(), $query);
        self::assertSame(self::MARKETPLACE, $query['marketplaceIds']);
        self::assertSame('offers,fulfillmentAvailability,issues', $query['includedData']);
        $payload = json_decode((string)$patch->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('PRODUCT', $payload['productType']);
        self::assertSame(['merge', 'merge'], array_column($payload['patches'], 'op'));
        self::assertSame('/attributes/purchasable_offer', $payload['patches'][0]['path']);
        self::assertSame([
            'marketplace_id' => self::MARKETPLACE,
            'currency' => 'USD',
            'audience' => 'ALL',
            'our_price' => [['schedule' => [['value_with_tax' => 12.34]]]],
        ], $payload['patches'][0]['value'][0]);
        self::assertSame('/attributes/fulfillment_availability', $payload['patches'][1]['path']);
        self::assertSame(['fulfillment_channel_code' => 'DEFAULT', 'quantity' => 0], $payload['patches'][1]['value'][0]);
    }

    public function testFulfilledByAmazonOnlySkuNeverGetsPatched(): void
    {
        $listing = $this->listing('12.34', 0);
        array_shift($listing['fulfillmentAvailability']);
        $adapter = $this->adapter($this->json($listing));
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        try {
            $adapter->apply(self::TOKEN_SETTINGS, $plan);
            self::fail('Only merchant-fulfilled offers may be updated.');
        } catch (Failure $failure) {
            self::assertSame('amazon_existing_offer_required', $failure->reason);
        }
        self::assertCount(1, $this->history);
        self::assertSame('GET', $this->history[0]['request']->getMethod());
    }

    public function testAcceptedItemWithAnErrorDoesNotSucceed(): void
    {
        $adapter = $this->adapter(
            $this->json($this->listing('14.00', 3)),
            $this->json([
                'sku' => self::SKU,
                'status' => 'ACCEPTED',
                'submissionId' => 'offline-receipt',
                'issues' => [['severity' => 'ERROR', 'message' => 'Raw error detail must not escape.']],
            ]),
        );
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        $this->expectExceptionMessage('amazon_listing_issue');
        $adapter->apply(self::TOKEN_SETTINGS, $plan);
    }

    public function testAnOutOfStockSkuWithExistingRetailAttributesCanBeRestocked(): void
    {
        $listing = $this->listing('12.34', 0);
        $listing['offers'] = [];
        $listing['attributes']['purchasable_offer'] = [[
            'marketplace_id' => self::MARKETPLACE,
            'currency' => 'USD',
            'audience' => 'ALL',
            'our_price' => [['schedule' => [['value_with_tax' => 12.34]]]],
        ]];
        $adapter = $this->adapter(
            $this->json($listing),
            $this->json(['sku' => self::SKU, 'status' => 'ACCEPTED', 'submissionId' => 'offline-receipt']),
            $this->json($listing),
        );
        $plan = $adapter->plan(self::TOKEN_SETTINGS, array_replace($this->offer(), ['quantity' => '2']));
        self::assertNull($adapter->apply(self::TOKEN_SETTINGS, $plan));
        self::assertSame(['matched' => false, 'price' => null, 'quantity' => 0], $adapter->observe(self::TOKEN_SETTINGS, $plan));
    }

    public function testAnotherMarketplaceAndBusinessTierDoNotVerifyRetailOffer(): void
    {
        $listing = $this->listing('12.34', 0);
        array_shift($listing['offers']);
        $adapter = $this->adapter($this->json($listing));
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        self::assertSame(['matched' => false, 'price' => null, 'quantity' => 0], $adapter->observe(self::TOKEN_SETTINGS, $plan));
    }

    public function testPlanIsBoundToSeller(): void
    {
        $adapter = $this->adapter();
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        $settings = array_replace(self::TOKEN_SETTINGS, ['account' => 'A2SELLER12345']);
        $this->expectExceptionMessage('invalid_amazon_offer_plan');
        $adapter->apply($settings, $plan);
    }

    private function offer(): array
    {
        return ['id' => self::SKU, 'price' => '14.00 USD', 'sale_price' => '12.34 USD', 'quantity' => '0'];
    }

    private function listing(string $amount, int $quantity): array
    {
        return [
            'sku' => self::SKU,
            'offers' => [
                ['marketplaceId' => self::MARKETPLACE, 'offerType' => 'B2C', 'price' => ['currencyCode' => 'USD', 'amount' => $amount]],
                ['marketplaceId' => self::MARKETPLACE, 'offerType' => 'B2B', 'price' => ['currencyCode' => 'USD', 'amount' => '12.34']],
                ['marketplaceId' => 'A2EUQ1WTGCTBG2', 'offerType' => 'B2C', 'price' => ['currencyCode' => 'CAD', 'amount' => '12.34']],
            ],
            'fulfillmentAvailability' => [
                ['fulfillmentChannelCode' => 'DEFAULT', 'quantity' => $quantity],
                ['fulfillmentChannelCode' => 'AMAZON_NA', 'quantity' => 0],
            ],
        ];
    }

    private function adapter(Response ...$responses): Amazon
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Amazon(new Http(new Client(['handler' => $stack])));
    }

    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
