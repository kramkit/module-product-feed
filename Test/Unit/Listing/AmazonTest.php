<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Listing;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Listing\Amazon;
use KramKit\ProductFeed\Model\Marketplace\Amazon as Marketplace;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

final class AmazonTest extends TestCase
{
    private const MARKET = 'ATVPDKIKX0DER';
    private const SKU = 'NEW/BOX+07';
    private const ASIN = 'B000TEST01';
    private const GTIN = '4006381333931';
    private const SETTINGS = ['account' => 'A1SELLER12345', 'token_env' => 'TEST_AMAZON_LISTING_TOKEN'];

    private array $history = [];
    private string|false $previousToken;

    protected function setUp(): void
    {
        $this->previousToken = getenv('TEST_AMAZON_LISTING_TOKEN');
        putenv('TEST_AMAZON_LISTING_TOKEN=offline-listing-token');
    }

    protected function tearDown(): void
    {
        putenv($this->previousToken === false ? 'TEST_AMAZON_LISTING_TOKEN' : 'TEST_AMAZON_LISTING_TOKEN=' . $this->previousToken);
    }

    public function testOfferOnlyPreviewCreatesOnceAndChecksLiveOffer(): void
    {
        $provider = $this->provider(
            $this->missing(),
            $this->json($this->catalog()),
            $this->json(['numberOfResults' => 0, 'items' => []]),
            $this->json(['restrictions' => []]),
            $this->json($this->definition('PRODUCT', 'LISTING_OFFER_ONLY')),
            $this->json(['sku' => self::SKU, 'status' => 'VALID']),
            $this->missing(),
            $this->json(['sku' => self::SKU, 'status' => 'ACCEPTED', 'submissionId' => 'receipt-1']),
            $this->json($this->listing('10.00')),
            $this->json($this->listing('12.34')),
        );
        $settings = self::SETTINGS + ['listing' => ['mode' => 'match', 'asin' => self::ASIN]];
        $plan = $provider->plan($settings, $this->row());
        self::assertSame([], $this->history);
        self::assertSame('12.34 USD', $plan['price']);
        self::assertSame(2, $plan['quantity']);
        self::assertStringNotContainsString('offline', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertSame('ready', $provider->check($settings, $plan)['state']);
        $submitted = $provider->advance($settings, $plan, []);
        self::assertSame('pending', $submitted['state']);
        self::assertSame('pending', $provider->observe($settings, $plan, $submitted['receipt'])['state']);
        $verified = $provider->observe($settings, $plan, $submitted['receipt']);
        self::assertSame('active', $verified['state']);
        self::assertSame(self::ASIN, $verified['receipt']['offer_id']);

        $preview = $this->history[5]['request'];
        $submission = $this->history[7]['request'];
        self::assertSame('PUT', $submission->getMethod());
        self::assertSame('GET', $this->history[6]['request']->getMethod());
        self::assertSame('/listings/2021-08-01/items/A1SELLER12345/NEW%2FBOX%2B07', $submission->getUri()->getPath());
        self::assertStringContainsString('mode=VALIDATION_PREVIEW', $preview->getUri()->getQuery());
        self::assertStringNotContainsString('mode=', $submission->getUri()->getQuery());
        self::assertSame('offline-listing-token', $submission->getHeaderLine('x-amz-access-token'));
        self::assertSame('LISTING_OFFER_ONLY', $plan['payload']['requirements']);
        self::assertSame(self::ASIN, $plan['payload']['attributes']['merchant_suggested_asin'][0]['value']);
        self::assertSame(2, $plan['payload']['attributes']['fulfillment_availability'][0]['quantity']);
        self::assertSame(12.34, $plan['payload']['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']);
    }

    public function testNewCatalogProductUsesNativeAttributesAndVerifiedGtin(): void
    {
        $provider = $this->provider(
            $this->missing(),
            $this->json(['numberOfResults' => 0, 'items' => []]),
            $this->json($this->definition('LUGGAGE', 'LISTING')),
            $this->json(['sku' => self::SKU, 'status' => 'VALID']),
            $this->missing(),
            $this->json(['sku' => self::SKU, 'status' => 'ACCEPTED', 'submissionId' => 'receipt-1']),
            $this->json($this->listing('12.34')),
            $this->json($this->catalog()),
        );
        $settings = self::SETTINGS + ['listing' => ['mode' => 'new', 'product_type' => 'LUGGAGE', 'attributes' => [
            'manufacturer' => [['value' => 'Example Brand', 'marketplace_id' => self::MARKET]],
        ]]];
        $plan = $provider->plan($settings, $this->row());
        self::assertSame('ean', $plan['payload']['attributes']['externally_assigned_product_identifier'][0]['type']);
        self::assertSame('Example Product', $plan['payload']['attributes']['item_name'][0]['value']);
        self::assertSame('Example Brand', $plan['payload']['attributes']['manufacturer'][0]['value']);
        self::assertSame('ready', $provider->check($settings, $plan)['state']);
        $receipt = $provider->advance($settings, $plan, [])['receipt'];
        self::assertSame('active', $provider->observe($settings, $plan, $receipt)['state']);
        self::assertStringContainsString('identifiersType=EAN', $this->history[1]['request']->getUri()->getQuery());
    }

    public function testDuplicateAndUnknownOwnershipPreventCreation(): void
    {
        $provider = $this->provider($this->json($this->listing('12.34')), $this->json($this->listing('12.34')));
        $settings = self::SETTINGS + ['listing' => ['mode' => 'match', 'asin' => self::ASIN]];
        $plan = $provider->plan($settings, $this->row());
        self::assertSame('conflict', $provider->advance($settings, $plan, [])['state']);
        self::assertSame('unconfirmed', $provider->observe($settings, $plan, ['interrupted' => true])['state']);
        self::assertSame(['GET', 'GET'], array_map(static fn(array $entry) => $entry['request']->getMethod(), $this->history));
    }

    private function row(): array
    {
        return [
            'id' => self::SKU, 'title' => 'Example Product', 'description' => 'An example product',
            'image_link' => 'https://merchant.example.test/example.png', 'condition' => 'new',
            'availability' => 'in_stock', 'quantity' => '2', 'price' => '15.00 USD', 'sale_price' => '12.34 USD', 'gtin' => self::GTIN,
        ];
    }

    private function listing(string $price): array
    {
        return [
            'sku' => self::SKU,
            'summaries' => [[
                'asin' => self::ASIN, 'marketplaceId' => self::MARKET, 'productType' => 'LUGGAGE',
                'conditionType' => 'new_new', 'status' => ['BUYABLE'],
            ]],
            'offers' => [[
                'marketplaceId' => self::MARKET, 'offerType' => 'B2C', 'price' => ['currencyCode' => 'USD', 'amount' => $price],
            ]],
            'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'DEFAULT', 'quantity' => 2]],
        ];
    }

    private function catalog(): array
    {
        return [
            'asin' => self::ASIN, 'summaries' => [['marketplaceId' => self::MARKET]],
            'identifiers' => [['marketplaceId' => self::MARKET, 'identifiers' => [['identifierType' => 'EAN', 'identifier' => self::GTIN]]]],
        ];
    }

    private function definition(string $type, string $requirements): array
    {
        return ['productType' => $type, 'requirements' => $requirements, 'requirementsEnforced' => 'ENFORCED'];
    }

    private function provider(Response ...$responses): Amazon
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Amazon(new Marketplace(new Http(new Client(['handler' => $stack]))));
    }

    private function missing(): Response
    {
        return new Response(404, ['Content-Type' => 'application/json'], '{"errors":[{"code":"NotFound"}]}');
    }

    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
