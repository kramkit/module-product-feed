<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Marketplace;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Marketplace\Walmart;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

class WalmartTest extends TestCase
{
    private const SKU = 'PACK/É 28';
    private const NODE = '1000005050';
    private const TOKEN_SETTINGS = [
        'account' => '43423324', 'ship_node' => self::NODE, 'token_env' => 'FEED_TEST_WALMART_TOKEN',
    ];
    private const CLIENT_SETTINGS = [
        'account' => '43423324',
        'ship_node' => self::NODE,
        'client_id_env' => 'FEED_TEST_WALMART_ID',
        'client_secret_env' => 'FEED_TEST_WALMART_SECRET',
        'channel_type' => '12345678-0000-0000-0000-1234567890ab',
    ];
    private const ENV = [
        'FEED_TEST_WALMART_TOKEN' => 'offline-token',
        'FEED_TEST_WALMART_ID' => 'offline-client',
        'FEED_TEST_WALMART_SECRET' => 'offline-secret',
        'FEED_TEST_WALMART_REFRESH' => 'offline-refresh',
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

    public function testClientCredentialsUpdateAndCheckInputQuantityAtExactNode(): void
    {
        $issuedToken = bin2hex(random_bytes(16));
        $adapter = $this->adapter(
            $this->json(['access_token' => $issuedToken, 'expires_in' => 900]),
            $this->json($this->item(34.50)),
            $this->json($this->inventory(11)),
            $this->json($this->priceReceipt()),
            $this->json($this->nodeReceipt('Success')),
            $this->json($this->item(24.50)),
            $this->json($this->inventory(5)),
        );
        $plan = $adapter->plan(self::CLIENT_SETTINGS, $this->offer());
        self::assertSame([], $this->history);
        self::assertSame('24.50 USD', $plan['price']);
        self::assertSame(5, $plan['quantity']);
        self::assertNull($adapter->apply(self::CLIENT_SETTINGS, $plan));
        self::assertSame(['matched' => true, 'price' => '24.50 USD', 'quantity' => 5], $adapter->observe(self::CLIENT_SETTINGS, $plan));

        $requests = array_column($this->history, 'request');
        self::assertSame(['POST', 'GET', 'GET', 'PUT', 'PUT', 'GET', 'GET'], array_map(static fn($r) => $r->getMethod(), $requests));
        self::assertSame('https://marketplace.walmartapis.com/v3/token', (string)$requests[0]->getUri());
        self::assertSame('Basic ' . base64_encode('offline-client:offline-secret'), $requests[0]->getHeaderLine('Authorization'));
        self::assertSame('grant_type=client_credentials', (string)$requests[0]->getBody());
        self::assertSame('/v3/price', $requests[3]->getUri()->getPath());
        self::assertSame('/v3/inventories/PACK%2F%C3%89%2028', $requests[4]->getUri()->getPath());
        self::assertSame('/v3/items/PACK%2F%C3%89%2028', $requests[5]->getUri()->getPath());
        self::assertSame('productIdType=SKU', $requests[5]->getUri()->getQuery());
        self::assertSame('shipNode=' . self::NODE, $requests[6]->getUri()->getQuery());
        self::assertSame('', $requests[4]->getHeaderLine('Authorization'));
        self::assertSame($issuedToken, $requests[4]->getHeaderLine('WM_SEC.ACCESS_TOKEN'));
        self::assertSame('us', $requests[4]->getHeaderLine('WM_MARKET'));
        self::assertSame('3.1', $requests[4]->getHeaderLine('WM_GLOBAL_VERSION'));
        self::assertSame('Walmart Marketplace', $requests[4]->getHeaderLine('WM_SVC.NAME'));
        self::assertSame(self::CLIENT_SETTINGS['channel_type'], $requests[4]->getHeaderLine('WM_CONSUMER.CHANNEL.TYPE'));
        $correlationIds = array_map(static fn($r) => $r->getHeaderLine('WM_QOS.CORRELATION_ID'), $requests);
        self::assertCount(7, array_unique($correlationIds));
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $correlationIds[0]);
        self::assertSame(['sku' => self::SKU, 'pricing' => [[
            'currentPriceType' => 'BASE', 'currentPrice' => ['currency' => 'USD', 'amount' => 24.5],
        ]]], json_decode((string)$requests[3]->getBody(), true, 16, JSON_THROW_ON_ERROR));
        self::assertSame(['inventories' => ['nodes' => [[
            'shipNode' => self::NODE, 'inputQty' => ['unit' => 'EACH', 'amount' => 5],
        ]]]], json_decode((string)$requests[4]->getBody(), true, 16, JSON_THROW_ON_ERROR));
    }

    public function testInventoryAcknowledgementMustSucceedAfterPriceUpdate(): void
    {
        $adapter = $this->adapter(
            $this->json($this->item(34.50)),
            $this->json($this->inventory(11)),
            $this->json($this->priceReceipt()),
            $this->json($this->nodeReceipt('Failure')),
        );
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        $this->expectExceptionMessage('walmart_inventory_rejected');
        $adapter->apply(self::TOKEN_SETTINGS, $plan);
    }

    public function testObservationDoesNotUseAnotherNodeOrAvailableToSell(): void
    {
        $nodeMissing = $this->inventory(11);
        array_shift($nodeMissing['nodes']);
        $adapter = $this->adapter(
            $this->json($this->item(24.50)),
            $this->json($this->inventory(11)),
            $this->json($this->item(24.50)),
            $this->json($nodeMissing),
        );
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        self::assertSame(['matched' => false, 'price' => '24.50 USD', 'quantity' => 11], $adapter->observe(self::TOKEN_SETTINGS, $plan));
        self::assertSame(['matched' => false, 'price' => '24.50 USD', 'quantity' => null], $adapter->observe(self::TOKEN_SETTINGS, $plan));
    }

    public function testWrongItemBlocksBothWrites(): void
    {
        $item = $this->item(24.50);
        $item['ItemResponse'][0]['sku'] = 'other-sku';
        $adapter = $this->adapter($this->json($item), $this->json($this->inventory(5)));
        $plan = $adapter->plan(self::TOKEN_SETTINGS, $this->offer());
        try {
            $adapter->apply(self::TOKEN_SETTINGS, $plan);
            self::fail('The existing managed SKU is required.');
        } catch (Failure $failure) {
            self::assertSame('walmart_existing_offer_required', $failure->reason);
        }
        self::assertCount(2, $this->history);
    }

    public function testDelegatedRefreshUsesSellerBinding(): void
    {
        $settings = self::CLIENT_SETTINGS + ['refresh_token_env' => 'FEED_TEST_WALMART_REFRESH'];
        $issuedToken = bin2hex(random_bytes(16));
        $adapter = $this->adapter(
            $this->json(['access_token' => $issuedToken, 'expires_in' => 900]),
            $this->json($this->item(24.50)),
            $this->json($this->inventory(5)),
        );
        $adapter->observe($settings, $adapter->plan($settings, $this->offer()));
        $request = $this->history[0]['request'];
        self::assertSame('43423324', $request->getHeaderLine('WM_PARTNER.ID'));
        self::assertSame('grant_type=refresh_token&refresh_token=offline-refresh', (string)$request->getBody());
    }

    public function testWarehouseFromFeedMustMatchConnection(): void
    {
        $adapter = $this->adapter();
        $this->expectExceptionMessage('invalid_walmart_ship_node');
        $adapter->plan(self::TOKEN_SETTINGS, array_replace($this->offer(), ['warehouse_id' => 'other-node']));
    }

    private function offer(): array
    {
        return ['id' => self::SKU, 'price' => '34.50 USD', 'sale_price' => '24.50 USD', 'quantity' => '5', 'warehouse_id' => self::NODE];
    }

    private function item(float $amount): array
    {
        return ['ItemResponse' => [['sku' => self::SKU, 'mart' => 'WALMART_US', 'price' => ['currency' => 'USD', 'amount' => $amount]]]];
    }

    private function inventory(int $amount): array
    {
        return ['sku' => self::SKU, 'nodes' => [
            ['shipNode' => self::NODE, 'inputQty' => ['unit' => 'EACH', 'amount' => $amount], 'availToSellQty' => ['unit' => 'EACH', 'amount' => 5]],
            ['shipNode' => '2000005050', 'inputQty' => ['unit' => 'EACH', 'amount' => 5]],
        ]];
    }

    private function priceReceipt(): array
    {
        return ['ItemPriceResponse' => ['sku' => self::SKU, 'mart' => 'WALMART_US', 'message' => 'Price update accepted.']];
    }

    private function nodeReceipt(string $status): array
    {
        return ['sku' => self::SKU, 'nodes' => [['shipNode' => self::NODE, 'status' => $status]]];
    }

    private function adapter(Response ...$responses): Walmart
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Walmart(new Http(new Client(['handler' => $stack])));
    }

    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json',], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
