<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Marketplace;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Marketplace\Kaufland;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

class KauflandTest extends TestCase
{
    private const UNIT_URL = 'https://sellerapi-playground.kaufland.com/v2/units/123456789?storefront=cz';
    private array $history = [];

    protected function setUp(): void
    {
        putenv('FEED_TEST_KAUFLAND_KEY=fixture-client-key');
        putenv('FEED_TEST_KAUFLAND_SECRET=fixture-secret-key');
        putenv('FEED_TEST_KAUFLAND_PARTNER_KEY=fixture-partner-key');
        putenv('FEED_TEST_KAUFLAND_PARTNER_SECRET=fixture-partner-secret');
    }

    protected function tearDown(): void
    {
        putenv('FEED_TEST_KAUFLAND_KEY');
        putenv('FEED_TEST_KAUFLAND_SECRET');
        putenv('FEED_TEST_KAUFLAND_PARTNER_KEY');
        putenv('FEED_TEST_KAUFLAND_PARTNER_SECRET');
    }

    public function testSignsExactUriAndBodyThenIndependentlyReadsBackCustomerPriceAndStock(): void
    {
        $connector = $this->connector(
            $this->unit(14000, 14000, 2),
            $this->unit(12340, 12340, 0),
            $this->unit(12340, 12200, 0),
            $this->unit(12340, 12340, 0)
        );
        $settings = $this->settings() + [
            'partner_client_key_env' => 'FEED_TEST_KAUFLAND_PARTNER_KEY',
            'partner_secret_key_env' => 'FEED_TEST_KAUFLAND_PARTNER_SECRET',
        ];
        $plan = $connector->plan($settings, $this->row());
        self::assertSame('123.40 CZK', $plan['price']);
        self::assertSame(['listing_price' => 12340, 'amount' => 0], $plan['payload']);
        self::assertSame([], $this->history);
        self::assertStringNotContainsString('SECRET', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertNull($connector->apply($settings, $plan));
        self::assertCount(2, $this->history);
        $patch = $this->history[1]['request'];
        self::assertSame('PATCH', $patch->getMethod());
        self::assertSame('{"listing_price":12340,"amount":0}', (string)$patch->getBody());
        self::assertSame('application/json', $patch->getHeaderLine('Content-Type'));
        self::assertSame(['matched' => false, 'price' => '122.00 CZK', 'quantity' => 0], $connector->observe($settings, $plan));
        self::assertSame(['matched' => true, 'price' => '123.40 CZK', 'quantity' => 0], $connector->observe($settings, $plan));

        foreach ($this->history as $entry) {
            $request = $entry['request'];
            self::assertSame(self::UNIT_URL, (string)$request->getUri());
            self::assertSame('fixture-client-key', $request->getHeaderLine('Shop-Client-Key'));
            self::assertSame('fixture-partner-key', $request->getHeaderLine('Shop-Partner-Client-Key'));
            self::assertSame('KramKit Product Feed', $request->getHeaderLine('User-Agent'));
            self::assertFalse($request->hasHeader('Authorization'));
            $timestamp = $request->getHeaderLine('Shop-Timestamp');
            self::assertTrue(ctype_digit($timestamp));
            $signed = $request->getMethod() . "\n" . self::UNIT_URL . "\n" . $request->getBody() . "\n" . $timestamp;
            self::assertSame(hash_hmac('sha256', $signed, 'fixture-secret-key'), $request->getHeaderLine('Shop-Signature'));
            self::assertSame(
                hash_hmac('sha256', $signed, 'fixture-partner-secret'),
                $request->getHeaderLine('Shop-Partner-Signature')
            );
        }
    }

    public function testRefusesWrongStorefrontOrNonMerchantStockBeforePatch(): void
    {
        foreach ([['storefront' => 'SK'], ['fulfillment_type' => 'fulfilled_by_kaufland']] as $wrong) {
            $connector = $this->connector($this->unit(14000, 14000, 2, $wrong));
            $plan = $connector->plan($this->settings(), $this->row());
            try {
                $connector->apply($this->settings(), $plan);
                self::fail('The inventory target must match the selected merchant unit.');
            } catch (Failure $failure) {
                self::assertSame('marketplace_offer_mismatch', $failure->reason);
            }
            self::assertCount(1, $this->history);
            self::assertSame('GET', $this->history[0]['request']->getMethod());
        }
    }

    public function testRequiresBothPartnerCredentialNames(): void
    {
        $connector = $this->connector();
        $this->expectExceptionMessage('invalid_marketplace_configuration');
        $connector->identity($this->settings() + ['partner_client_key_env' => 'FEED_TEST_KAUFLAND_PARTNER_KEY']);
    }

    private function settings(): array
    {
        return ['environment' => 'playground', 'storefront' => 'cz',
            'client_key_env' => 'FEED_TEST_KAUFLAND_KEY', 'secret_key_env' => 'FEED_TEST_KAUFLAND_SECRET'];
    }

    private function row(): array
    {
        return ['id' => 'COAT/ÉU-007', 'marketplace_id' => '123456789', 'price' => '140.00 CZK',
            'sale_price' => '123.40 CZK', 'quantity' => '0'];
    }

    private function connector(Response ...$responses): Kaufland
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Kaufland(new Http(new Client(['handler' => $stack])));
    }

    private function unit(int $listingPrice, int $customerPrice, int $stock, array $override = []): Response
    {
        return new Response(200, [], json_encode(['data' => $override + [
            'id_unit' => 123456789,
            'id_offer' => 'COAT/ÉU-007',
            'storefront' => 'CZ',
            'currency' => 'CZK',
            'fulfillment_type' => 'fulfilled_by_merchant',
            'listing_price' => $listingPrice,
            'price' => $customerPrice,
            'amount' => $stock,
        ]], JSON_THROW_ON_ERROR));
    }
}
