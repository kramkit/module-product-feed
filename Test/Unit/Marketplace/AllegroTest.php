<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Marketplace;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Marketplace\Allegro;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

class AllegroTest extends TestCase
{
    private const OFFER_URL = 'https://api.allegro.pl.allegrosandbox.pl/sale/product-offers/123456789';
    private const OPERATION_ID = 'ea5dd966-d370-44f7-bb30-3631e3511536';
    private array $history = [];

    protected function setUp(): void
    {
        putenv('FEED_TEST_ALLEGRO_TOKEN=fixture-token');
    }

    protected function tearDown(): void
    {
        putenv('FEED_TEST_ALLEGRO_TOKEN');
    }

    public function testPlansWithoutCredentialsAndTreatsAsyncAcceptanceAsPending(): void
    {
        $offer = self::OFFER_URL;
        $operationUrl = $offer . '/operations/' . self::OPERATION_ID;
        $connector = $this->connector(
            $this->account(),
            $this->offer('13.00', 2),
            new Response(202, ['Location' => $operationUrl]),
            $this->account(),
            new Response(202, ['Retry-After' => '5']),
            $this->account(),
            new Response(303, ['Location' => $offer]),
            $this->offer('12', 0)
        );
        $plan = $connector->plan($this->settings(), $this->row());
        self::assertSame('12.00 PLN', $plan['price']);
        self::assertSame(0, $plan['quantity']);
        self::assertStringNotContainsString('TOKEN', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->history);

        $operation = $connector->apply($this->settings(), $plan);
        self::assertSame(self::OPERATION_ID, $operation);
        $patch = $this->history[2]['request'];
        self::assertSame('PATCH', $patch->getMethod());
        self::assertSame($offer, (string)$patch->getUri());
        self::assertSame('Bearer fixture-token', $patch->getHeaderLine('Authorization'));
        self::assertSame('application/vnd.allegro.public.v1+json', $patch->getHeaderLine('Content-Type'));
        self::assertSame([
            'sellingMode' => ['price' => ['amount' => '12.00', 'currency' => 'PLN']],
            'stock' => ['available' => 0, 'unit' => 'UNIT'],
        ], json_decode((string)$patch->getBody(), true, 16, JSON_THROW_ON_ERROR));

        try {
            $connector->observe($this->settings(), $plan, $operation);
            self::fail('A pending operation must not be verified.');
        } catch (Failure $failure) {
            self::assertSame('operation_pending', $failure->reason);
            self::assertTrue($failure->retryable);
            self::assertSame(5, $failure->retryAfter);
        }
        self::assertCount(5, $this->history);
        self::assertSame($operationUrl, (string)$this->history[4]['request']->getUri());
        self::assertSame(
            ['matched' => true, 'price' => '12.00 PLN', 'quantity' => 0],
            $connector->observe($this->settings(), $plan, $operation)
        );
        self::assertSame($operationUrl, (string)$this->history[6]['request']->getUri());
        self::assertSame($offer, (string)$this->history[7]['request']->getUri());
    }

    public function testFailsBeforeWriteOnWrongSellerOrWrongOfferMapping(): void
    {
        $connector = $this->connector($this->account('41'));
        $plan = $connector->plan($this->settings(), $this->row());
        try {
            $connector->apply($this->settings(), $plan);
            self::fail('Wrong account must not be written.');
        } catch (Failure $failure) {
            self::assertSame('marketplace_account_mismatch', $failure->reason);
        }
        self::assertCount(1, $this->history);

        $connector = $this->connector($this->account(), $this->offer('13.00', 2, 'wrong-sku'));
        try {
            $connector->apply($this->settings(), $plan);
            self::fail('Wrong SKU must not be written.');
        } catch (Failure $failure) {
            self::assertSame('marketplace_offer_mismatch', $failure->reason);
        }
        self::assertCount(2, $this->history);
    }

    public function testRejectsOffHostOperationLocationAndDoesNotFollowIt(): void
    {
        $connector = $this->connector(
            $this->account(),
            $this->offer('13.00', 2),
            new Response(202, [
                'Location' => 'https://example.invalid/sale/product-offers/123456789/operations/' . self::OPERATION_ID,
            ])
        );
        $plan = $connector->plan($this->settings(), $this->row());
        try {
            $connector->apply($this->settings(), $plan);
            self::fail('An operation outside the configured API must be rejected.');
        } catch (Failure $failure) {
            self::assertSame('invalid_allegro_operation_location', $failure->reason);
            self::assertFalse($failure->retryable);
        }
        self::assertCount(3, $this->history);
    }

    public function testAlreadyMatchingOfferDoesNotGetPatched(): void
    {
        $connector = $this->connector($this->account(), $this->offer('12.00', 0));
        self::assertNull($connector->apply($this->settings(), $connector->plan($this->settings(), $this->row())));
        self::assertCount(2, $this->history);
    }

    private function settings(): array
    {
        return ['environment' => 'sandbox', 'marketplace' => 'allegro-pl', 'account' => '42',
            'token_env' => 'FEED_TEST_ALLEGRO_TOKEN'];
    }

    private function row(): array
    {
        return ['id' => 'COAT/ÉU-007', 'marketplace_id' => '123456789', 'price' => '13.00 PLN',
            'sale_price' => '12.00 PLN', 'quantity' => '0'];
    }

    private function connector(Response ...$responses): Allegro
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Allegro(new Http(new Client(['handler' => $stack])));
    }

    private function account(string $id = '42'): Response
    {
        return new Response(200, [], json_encode(['id' => $id], JSON_THROW_ON_ERROR));
    }

    private function offer(string $amount, int $stock, string $sku = 'COAT/ÉU-007'): Response
    {
        return new Response(200, [], json_encode([
            'id' => '123456789',
            'external' => ['id' => $sku],
            'publication' => ['marketplaces' => ['base' => ['id' => 'allegro-pl']]],
            'sellingMode' => ['format' => 'BUY_NOW', 'price' => ['amount' => $amount, 'currency' => 'PLN']],
            'stock' => ['available' => $stock, 'unit' => 'UNIT'],
        ], JSON_THROW_ON_ERROR));
    }
}
