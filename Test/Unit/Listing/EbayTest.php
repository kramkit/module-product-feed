<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Listing;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Listing\Ebay;
use KramKit\ProductFeed\Model\Marketplace\Ebay as Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

final class EbayTest extends TestCase
{
    private const SETTINGS = [
        'account' => 'merchant', 'environment' => 'sandbox', 'marketplace' => 'EBAY_DE',
        'token_env' => 'FEED_TEST_EBAY_LISTING_SELLER', 'taxonomy_token_env' => 'FEED_TEST_EBAY_LISTING_TAXONOMY',
        'listing' => [
            'reserved_sku' => true, 'category_id' => '123', 'merchant_location_key' => 'warehouse+1',
            'fulfillment_policy_id' => '101', 'payment_policy_id' => '202', 'return_policy_id' => '303',
            'aspects' => ['Marke' => 'Nørd', 'Farbe' => 'Blau'],
        ],
    ];
    private const ROW = [
        'id' => 'ITEM+42', 'title' => 'Travel kit – Größe M', 'description' => 'A travel kit for cafés & shops.',
        'price' => '15.00 EUR', 'sale_price' => '12.00 EUR', 'quantity' => '4', 'availability' => 'in_stock',
        'condition' => 'new', 'image_link' => 'https://merchant.example/product.png',
        'additional_image_link' => 'https://merchant.example/detail.png',
    ];
    private const EMPTY = ['total' => 0, 'offers' => []];
    private const OFFER = ['offerId' => '741', 'sku' => 'ITEM+42'];
    private array $history = [];

    protected function setUp(): void
    {
        putenv('FEED_TEST_EBAY_LISTING_SELLER=fixture-seller');
        putenv('FEED_TEST_EBAY_LISTING_TAXONOMY=fixture-app');
    }

    protected function tearDown(): void
    {
        putenv('FEED_TEST_EBAY_LISTING_SELLER');
        putenv('FEED_TEST_EBAY_LISTING_TAXONOMY');
    }

    private function provider(array|Response|\Throwable ...$items): Ebay
    {
        $responses = array_map(static fn($item) => is_array($item)
            ? new Response(200, [], json_encode($item, JSON_THROW_ON_ERROR)) : $item, $items);
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $http = new Http(new Client(['handler' => $stack]));
        return new Ebay($http, new Connection($http));
    }

    private function missing(int $code = 25710, int $status = 404): Response
    {
        return $this->response($status, ['errors' => [['domain' => 'API_INVENTORY', 'errorId' => $code]]]);
    }

    private function response(int $status, array $payload): Response
    {
        return new Response($status, [], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function metadata(string $market = 'EBAY_DE', string $condition = '1000'): array
    {
        return [
            ['merchantLocationKey' => 'warehouse+1', 'merchantLocationStatus' => 'ENABLED'],
            ['marketplaceId' => $market, 'fulfillmentPolicyId' => '101', 'shippingOptions' => [['costType' => 'FLAT_RATE']]],
            ['marketplaceId' => 'EBAY_DE', 'paymentPolicyId' => '202'],
            ['marketplaceId' => 'EBAY_DE', 'returnPolicyId' => '303'],
            ['categoryTreeId' => '77'],
            ['aspects' => [
                ['localizedAspectName' => 'Marke', 'aspectConstraint' => ['aspectRequired' => true, 'itemToAspectCardinality' => 'SINGLE']],
                ['localizedAspectName' => 'Farbe', 'aspectConstraint' => ['aspectRequired' => true, 'aspectMode' => 'SELECTION_ONLY'],
                    'aspectValues' => [['localizedValue' => 'Blau']]],
            ]],
            ['itemConditionPolicies' => [['categoryId' => '123', 'itemConditions' => [['conditionId' => $condition]]]]],
        ];
    }

    public function testCreatesInventoryOfferAndPublishesOneMutationAtATime(): void
    {
        $plan = $this->provider()->plan(self::SETTINGS, self::ROW);
        self::assertSame('12.00 EUR', $plan['price']);
        self::assertSame(4, $plan['quantity']);
        self::assertSame('ITEM+42', $plan['sku']);
        self::assertSame([], $this->history);
        self::assertStringNotContainsString('TOKEN', json_encode($plan, JSON_THROW_ON_ERROR));
        self::assertSame('de-DE', $plan['content_language']);
        $inventory = ['sku' => $plan['sku']] + $plan['inventory'];
        $draft = self::OFFER + ['status' => 'UNPUBLISHED'] + $plan['offer'];
        $published = ['status' => 'PUBLISHED', 'listing' => ['listingId' => '990', 'listingStatus' => 'ACTIVE']] + $draft;
        $offers = ['total' => 1, 'offers' => [self::OFFER]];
        $metadata = $this->metadata();
        $provider = $this->provider(
            self::EMPTY, $this->missing(), ...$metadata,
        );
        self::assertSame('ready', $provider->check(self::SETTINGS, $plan)['state']);
        self::assertSame(['GET'], array_values(array_unique(array_column($this->requests(), 'method'))));
        self::assertSame('Bearer fixture-app', $this->history[6]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer fixture-app', $this->history[7]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer fixture-seller', $this->history[8]['request']->getHeaderLine('Authorization'));
        self::assertSame('sku=ITEM%2B42&limit=2', $this->history[0]['request']->getUri()->getQuery());
        $provider = $this->provider(...array_merge($metadata, [$this->missing(25713), $this->missing(25702, 400), new Response(204)]));
        $step = $provider->advance(self::SETTINGS, $plan, []);
        self::assertSame('pending', $step['state']);
        self::assertSame([['method' => 'PUT', 'path' => '/sell/inventory/v1/inventory_item/ITEM%2B42', 'body' => $plan['inventory']]], $this->writes());
        self::assertSame('de-DE', $this->history[9]['request']->getHeaderLine('Content-Language'));

        $provider = $this->provider($this->missing());
        self::assertSame('pending', $provider->observe(self::SETTINGS, $plan, $step['receipt'])['state']);
        $provider = $this->provider($inventory, self::EMPTY);
        $step = $provider->observe(self::SETTINGS, $plan, $step['receipt']);
        self::assertSame('action_required', $step['state']);
        self::assertSame([], $this->writes());
        $provider = $this->provider($inventory, self::EMPTY, $this->response(201, ['offerId' => '741']));
        $step = $provider->advance(self::SETTINGS, $plan, $step['receipt']);
        self::assertSame('pending', $step['state']);
        self::assertSame('741', $step['receipt']['offer_id']);
        self::assertSame([['method' => 'POST', 'path' => '/sell/inventory/v1/offer', 'body' => $plan['offer']]], $this->writes());

        $provider = $this->provider($offers, $draft);
        $step = $provider->observe(self::SETTINGS, $plan, $step['receipt']);
        self::assertSame('action_required', $step['state']);
        self::assertSame([], $this->writes());
        $provider = $this->provider(...array_merge($metadata, [$inventory, $offers, $draft, ['listingId' => '990']]));
        $step = $provider->advance(self::SETTINGS, $plan, $step['receipt']);
        self::assertSame('pending', $step['state']);
        self::assertSame([['method' => 'POST', 'path' => '/sell/inventory/v1/offer/741/publish', 'body' => null]], $this->writes());

        $provider = $this->provider($offers, $draft);
        self::assertSame('pending', $provider->observe(self::SETTINGS, $plan, $step['receipt'])['state']);
        $provider = $this->provider($offers, $published);
        $step = $provider->observe(self::SETTINGS, $plan, $step['receipt']);
        self::assertSame('active', $step['state']);
        self::assertSame(['step' => 'active', 'offer_id' => '741', 'listing_id' => '990'], $step['receipt']);
        self::assertSame([], $this->writes());
    }

    public function testDoesNotReplaceExistingInventoryOrAdoptOffers(): void
    {
        $plan = $this->provider()->plan(self::SETTINGS, self::ROW);
        $inventory = ['sku' => $plan['sku']] + $plan['inventory'];
        foreach ([['total' => 1, 'offers' => [self::OFFER]], ['total' => 3, 'offers' => []]] as $offers) {
            $provider = $this->provider($offers);
            self::assertSame('ebay_offer_exists', $provider->check(self::SETTINGS, $plan)['code']);
            self::assertSame([], $this->writes());
        }
        $provider = $this->provider(...array_merge($this->metadata(), [self::EMPTY, $inventory]));
        self::assertSame('ebay_inventory_exists', $provider->advance(self::SETTINGS, $plan, [])['code']);
        self::assertSame([], $this->writes());
        $provider = $this->provider($inventory, ['total' => 1, 'offers' => [self::OFFER]]);
        self::assertSame('conflict', $provider->advance(self::SETTINGS, $plan, ['step' => 'inventory_verified'])['state']);
        self::assertSame([], $this->writes());
    }

    public function testReconcilesLostAcknowledgementsWithoutRepeatingWrites(): void
    {
        $plan = $this->provider()->plan(self::SETTINGS, self::ROW);
        $inventory = ['sku' => $plan['sku']] + $plan['inventory'];
        $offers = ['total' => 1, 'offers' => [self::OFFER]];
        $lost = new ConnectException('Sensitive remote details', new Request('POST', 'https://api.sandbox.ebay.com'));
        $provider = $this->provider($inventory, self::EMPTY, $lost);
        $result = $provider->advance(self::SETTINGS, $plan, ['step' => 'inventory_verified']);
        self::assertSame('unconfirmed', $result['state']);
        self::assertSame(['step' => 'offer_uncertain'], $result['receipt']);
        self::assertCount(1, $this->writes());

        $provider = $this->provider($inventory, $offers);
        $result = $provider->observe(self::SETTINGS, $plan, $result['receipt']);
        self::assertSame('ebay_offer_ownership_unconfirmed', $result['code']);
        self::assertArrayNotHasKey('offer_id', $result['receipt']);
        self::assertSame([], $this->writes());

        $draft = self::OFFER + ['status' => 'UNPUBLISHED'] + $plan['offer'];
        $provider = $this->provider(...array_merge($this->metadata(), [$inventory, $offers, $draft, new Response(503)]));
        $result = $provider->advance(self::SETTINGS, $plan, ['step' => 'offer_verified', 'offer_id' => '741']);
        self::assertSame(['step' => 'publish_uncertain', 'offer_id' => '741'], $result['receipt']);
        self::assertCount(1, $this->writes());

        $provider = $this->provider($offers, $draft);
        $result = $provider->observe(self::SETTINGS, $plan, $result['receipt']);
        self::assertSame('unconfirmed', $result['state']);
        self::assertSame([], $this->writes());
        $published = ['status' => 'PUBLISHED', 'listing' => ['listingId' => '990', 'listingStatus' => 'ACTIVE']] + $draft;
        $provider = $this->provider($offers, $published);
        self::assertSame('active', $provider->observe(self::SETTINGS, $plan, ['interrupted' => true, 'step' => 'offer_verified', 'offer_id' => '741'])['state']);
        self::assertSame([], $this->writes());

        $provider = $this->provider($this->missing(), self::EMPTY);
        $result = $provider->observe(self::SETTINGS, $plan, []);
        self::assertSame('unconfirmed', $result['state']);
        self::assertSame(['step' => 'inventory_uncertain'], $result['receipt']);
        self::assertSame([], $this->writes());
    }

    public function testChecksPolicyCategoryAspectValuesAndExplicitUsedCondition(): void
    {
        $settings = self::SETTINGS;
        $settings['listing']['condition_code'] = 'USED_GOOD';
        $plan = $this->provider()->plan($settings, ['condition' => 'used'] + self::ROW);
        self::assertSame('5000', $plan['condition_id']);
        self::assertSame('USED_GOOD', $plan['inventory']['condition']);
        $metadata = $this->metadata();
        $provider = $this->provider(self::EMPTY, $this->missing(), ...$metadata);
        self::assertSame('ebay_condition_unavailable', $provider->check($settings, $plan)['code']);
        $metadata = $this->metadata('EBAY_US');
        $provider = $this->provider(self::EMPTY, $this->missing(), ...$metadata);
        self::assertSame('ebay_fulfillment_policy_mismatch', $provider->check($settings, $plan)['code']);
        $settings['listing']['aspects']['Farbe'] = 'Rot';
        $plan = $this->provider()->plan($settings, ['condition' => 'used'] + self::ROW);
        $provider = $this->provider(self::EMPTY, $this->missing(), ...$this->metadata('EBAY_DE', '5000'));
        self::assertSame('ebay_aspect_value_invalid', $provider->check($settings, $plan)['code']);
        self::assertSame([], $this->writes());
    }

    public function testUsesSeparateSellerAndApplicationOAuthGrants(): void
    {
        $settings = self::SETTINGS;
        unset($settings['token_env'], $settings['taxonomy_token_env']);
        $settings += ['client_id_env' => 'FEED_TEST_EBAY_APP', 'client_secret_env' => 'FEED_TEST_EBAY_SECRET',
            'refresh_token_env' => 'FEED_TEST_EBAY_REFRESH'];
        putenv('FEED_TEST_EBAY_APP=fixture-app-id');
        putenv('FEED_TEST_EBAY_SECRET=fixture-app-secret');
        putenv('FEED_TEST_EBAY_REFRESH=fixture-refresh');
        try {
            $metadata = $this->metadata();
            array_splice($metadata, 4, 0, [['access_token' => 'fixture-app']]);
            $provider = $this->provider(['access_token' => 'fixture-seller'], self::EMPTY, $this->missing(), ...$metadata);
            $plan = $provider->plan($settings, self::ROW);
            self::assertSame('ready', $provider->check($settings, $plan)['state']);
            $seller = $this->history[0]['request'];
            $application = $this->history[7]['request'];
            parse_str((string)$seller->getBody(), $sellerForm);
            parse_str((string)$application->getBody(), $applicationForm);
            self::assertSame([
                'grant_type' => 'refresh_token', 'refresh_token' => 'fixture-refresh',
                'scope' => 'https://api.ebay.com/oauth/api_scope/sell.inventory https://api.ebay.com/oauth/api_scope/sell.account.readonly',
            ], $sellerForm);
            self::assertSame([
                'grant_type' => 'client_credentials', 'scope' => 'https://api.ebay.com/oauth/api_scope',
            ], $applicationForm);
            self::assertSame('Bearer fixture-app', $this->history[8]['request']->getHeaderLine('Authorization'));
        } finally {
            putenv('FEED_TEST_EBAY_APP');
            putenv('FEED_TEST_EBAY_SECRET');
            putenv('FEED_TEST_EBAY_REFRESH');
        }
    }

    public function testTreatsUnexpectedAbsenceAsAnErrorAndKeepsOnlyNumericRejectionCodes(): void
    {
        $plan = $this->provider()->plan(self::SETTINGS, self::ROW);
        $provider = $this->provider($this->missing(25709));
        try {
            $provider->check(self::SETTINGS, $plan);
            self::fail('An unrelated error was accepted as proof of absence.');
        } catch (Failure $failure) {
            self::assertSame('ebay_inventory_read_failed', $failure->reason);
        }
        self::assertSame([], $this->writes());
        $inventory = ['sku' => $plan['sku']] + $plan['inventory'];
        $error = $this->response(400, ['errors' => [[
            'domain' => 'API_INVENTORY', 'errorId' => 25709, 'message' => 'Private seller data',
        ]]]);
        $provider = $this->provider($inventory, self::EMPTY, $error);
        self::assertSame([
            'state' => 'rejected', 'code' => 'ebay_rejected_25709',
            'receipt' => ['step' => 'offer_rejected', 'error_code' => 'ebay_rejected_25709'],
        ], $provider->advance(self::SETTINGS, $plan, ['step' => 'inventory_verified']));
        self::assertCount(1, $this->writes());
    }

    public function testRequiresExplicitStandaloneVariantMapping(): void
    {
        $row = ['item_group_id' => 'PARENT', 'color' => 'Blau', 'size' => 'M'] + self::ROW;
        $provider = $this->provider();
        try {
            $provider->plan(self::SETTINGS, $row);
            self::fail('Variant opt-in was bypassed.');
        } catch (Failure $failure) {
            self::assertSame('ebay_variant_requires_individual_opt_in', $failure->reason);
        }
        $settings = self::SETTINGS;
        $settings['listing']['sell_variant_individually'] = true;
        $settings['listing']['variant_aspects'] = ['color' => 'Farbe', 'size' => 'Größe'];
        $plan = $provider->plan($settings, $row);
        self::assertSame(['Blau'], $plan['inventory']['product']['aspects']['Farbe']);
        self::assertSame(['M'], $plan['inventory']['product']['aspects']['Größe']);
        self::assertSame($row['id'], $plan['offer']['sku']);
        self::assertSame([], $this->history);
        $settings['listing']['aspects']['Farbe'] = 'Rot';
        $this->expectExceptionMessage('ebay_variant_aspect_conflict');
        $provider->plan($settings, $row);
    }

    public function testStopsOnMismatchedOrHeldPublication(): void
    {
        $plan = $this->provider()->plan(self::SETTINGS, self::ROW);
        $offers = ['total' => 1, 'offers' => [self::OFFER]];
        $receipt = ['step' => 'publish_acknowledged', 'offer_id' => '741', 'listing_id' => '990'];
        $expected = self::OFFER + ['status' => 'PUBLISHED'] + $plan['offer'];
        $provider = $this->provider($offers, ['listing' => ['listingId' => '991', 'listingStatus' => 'ACTIVE']] + $expected);
        self::assertSame('ebay_listing_read_mismatch', $provider->observe(self::SETTINGS, $plan, $receipt)['code']);
        $provider = $this->provider($offers, ['listing' => ['listingId' => '990', 'listingStatus' => 'ACTIVE', 'listingOnHold' => true]] + $expected);
        self::assertSame('ebay_listing_not_active', $provider->observe(self::SETTINGS, $plan, $receipt)['code']);
        $provider = $this->provider($offers, ['categoryId' => '999'] + $expected);
        self::assertSame('ebay_offer_read_mismatch', $provider->observe(self::SETTINGS, $plan, $receipt)['code']);
        self::assertSame([], $this->writes());
    }

    private function requests(): array
    {
        return array_map(static fn(array $item) => [
            'method' => $item['request']->getMethod(), 'path' => $item['request']->getUri()->getPath(),
            'body' => json_decode((string)$item['request']->getBody(), true),
        ], $this->history);
    }

    private function writes(): array
    {
        return array_values(array_filter($this->requests(), static fn(array $item) => $item['method'] !== 'GET'));
    }
}
