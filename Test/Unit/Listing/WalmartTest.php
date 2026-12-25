<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Listing;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Listing\Walmart;
use KramKit\ProductFeed\Model\Marketplace\Walmart as Marketplace;
use KramKit\ProductFeed\Model\Remote\Http;
use PHPUnit\Framework\TestCase;

final class WalmartTest extends TestCase
{
    private const SKU = 'BOX/007';
    private const NODE = '1000005050';
    private const GTIN = '04006381333931';
    private const WPID = '0RCPILAXM0C1';
    private const FEED = 'F129C19240844B97A3C6AD8F1A2C4997@AU8BAQA';
    private const VERSION = '5.0.20260607-22_38_54-api';
    private const SETTINGS = ['account' => '43423324', 'ship_node' => self::NODE, 'token_env' => 'TEST_WALMART_LISTING_TOKEN'];

    private array $history = [];
    private string|false $previousToken;

    protected function setUp(): void
    {
        $this->previousToken = getenv('TEST_WALMART_LISTING_TOKEN');
        putenv('TEST_WALMART_LISTING_TOKEN=offline-listing-token');
    }

    protected function tearDown(): void
    {
        putenv($this->previousToken === false ? 'TEST_WALMART_LISTING_TOKEN' : 'TEST_WALMART_LISTING_TOKEN=' . $this->previousToken);
    }

    public function testMatchingOfferNeedsFeedAndSeparateInventoryWriteThenPublishedReadback(): void
    {
        $provider = $this->provider(
            $this->missing(),
            $this->missing(),
            $this->json(['items' => [['feedType' => 'MP_ITEM_MATCH']]]),
            $this->json(['schema' => $this->schema()]),
            $this->missing(),
            $this->json(['feedId' => self::FEED]),
            $this->json(['feedId' => self::FEED, 'feedStatus' => 'INPROGRESS']),
            $this->json($this->processedFeed()),
            $this->json($this->item(false)),
            $this->json($this->inventory(0)),
            $this->json($this->item(false)),
            $this->json($this->inventory(0)),
            $this->json(['sku' => self::SKU, 'nodes' => [['shipNode' => self::NODE, 'status' => 'Success']]]),
            $this->json($this->item(true)),
            $this->json($this->inventory(2)),
        );
        $settings = $this->settings('match');
        $plan = $provider->plan($settings, $this->row());
        self::assertSame([], $this->history);
        self::assertSame('12.34 USD', $plan['price']);
        self::assertSame(2, $plan['quantity']);
        self::assertSame('ready', $provider->check($settings, $plan)['state']);
        $submission = $provider->advance($settings, $plan, []);
        self::assertSame('pending', $submission['state']);
        self::assertSame('pending', $provider->observe($settings, $plan, $submission['receipt'])['state']);
        $readyForInventory = $provider->observe($settings, $plan, $submission['receipt']);
        self::assertSame('action_required', $readyForInventory['state']);
        $stock = $provider->advance($settings, $plan, $readyForInventory['receipt']);
        self::assertSame('pending', $stock['state']);
        $verified = $provider->observe($settings, $plan, $stock['receipt']);
        self::assertSame('active', $verified['state']);
        self::assertSame(self::WPID, $verified['receipt']['offer_id']);

        $feed = $this->history[5]['request'];
        self::assertSame('POST', $feed->getMethod());
        self::assertSame('/v3/feeds', $feed->getUri()->getPath());
        self::assertSame('feedType=MP_ITEM_MATCH', $feed->getUri()->getQuery());
        self::assertSame('offline-listing-token', $feed->getHeaderLine('WM_SEC.ACCESS_TOKEN'));
        $body = json_decode((string)$feed->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(self::GTIN, $body['MPItem'][0]['Item']['productIdentifiers']['productId']);
        self::assertSame(12.34, $body['MPItem'][0]['Item']['price']);
        self::assertStringContainsString('%40', $this->history[6]['request']->getUri()->getPath());
        $inventory = $this->history[12]['request'];
        self::assertSame('PUT', $inventory->getMethod());
        self::assertSame('/v3/inventories/BOX%2F007', $inventory->getUri()->getPath());
        self::assertSame(['inventories' => ['nodes' => [[
            'shipNode' => self::NODE, 'inputQty' => ['unit' => 'EACH', 'amount' => 2],
        ]]]], json_decode((string)$inventory->getBody(), true, 32, JSON_THROW_ON_ERROR));
        self::assertSame('shipNode=' . self::NODE, $this->history[14]['request']->getUri()->getQuery());
    }

    public function testNewListingUsesProductTypeAndRejectsMissingNativeRequiredFields(): void
    {
        $schema = $this->schema();
        $schema['properties']['MPItem']['items'] = ['type' => 'object', 'required' => ['Orderable', 'Visible'], 'properties' => [
            'Visible' => ['type' => 'object', 'properties' => ['Cooking Aprons' => [
                'type' => 'object', 'required' => ['manufacturer', 'color'],
            ]]],
        ]];
        $provider = $this->provider($this->missing(), $this->missing(), $this->json([]), $this->json(['schema' => $schema]));
        $settings = $this->settings('new');
        $settings['listing'] += ['product_type' => 'Cooking Aprons', 'visible' => ['manufacturer' => 'Example Brand']];
        $plan = $provider->plan($settings, $this->row());
        $item = $plan['payload']['MPItem'][0];
        self::assertSame('Cooking Aprons', $item['Orderable']['specProductType']);
        self::assertSame('Example Product', $item['Visible']['Cooking Aprons']['productName']);
        self::assertSame('Example Brand', $item['Visible']['Cooking Aprons']['manufacturer']);
        $result = $provider->check($settings, $plan);
        self::assertSame('rejected', $result['state']);
        self::assertSame('walmart_listing_schema_rejected', $result['code']);
        self::assertSame('/v3/items/spec', $this->history[3]['request']->getUri()->getPath());
        $body = json_decode((string)$this->history[3]['request']->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['Cooking Aprons'], $body['productTypes']);
    }

    public function testNewListingSubmitsFullItemAndRecognizesAlreadyMatchingStock(): void
    {
        $schema = $this->schema();
        $schema['properties']['MPItem']['items']['required'] = ['Orderable', 'Visible'];
        $item = $this->item(true);
        $item['ItemResponse'][0]['productType'] = 'Cooking Aprons';
        $provider = $this->provider(
            $this->missing(), $this->missing(), $this->json([]), $this->json(['schema' => $schema]),
            $this->missing(), $this->json(['feedId' => self::FEED]), $this->json($this->processedFeed()),
            $this->json($item), $this->json($this->inventory(2)),
        );
        $settings = $this->settings('new');
        $settings['listing'] += ['product_type' => 'Cooking Aprons'];
        $plan = $provider->plan($settings, $this->row());
        self::assertSame('ready', $provider->check($settings, $plan)['state']);
        $receipt = $provider->advance($settings, $plan, [])['receipt'];
        self::assertSame('active', $provider->observe($settings, $plan, $receipt)['state']);
        self::assertSame('feedType=MP_ITEM', $this->history[5]['request']->getUri()->getQuery());
        self::assertCount(9, $this->history);
    }

    public function testExternalSchemaReferencesAreUnavailable(): void
    {
        $schema = $this->schema();
        $schema['properties']['MPItemFeedHeader'] = ['$ref' => 'file:///etc/hosts'];
        $provider = $this->provider(
            $this->missing(), $this->missing(), $this->json(['items' => [['feedType' => 'MP_ITEM_MATCH']]]),
            $this->json(['schema' => $schema]),
        );
        $settings = $this->settings('match');
        $this->expectExceptionMessage('invalid_walmart_listing_schema');
        $provider->check($settings, $provider->plan($settings, $this->row()));
    }

    public function testInterruptedStockWriteCannotReenableAWrongQuantity(): void
    {
        $provider = $this->provider($this->json($this->item(true)), $this->json($this->inventory(0)));
        $settings = $this->settings('match');
        $receipt = ['operation' => self::FEED, 'step' => 'inventory', 'offer_id' => self::WPID, 'interrupted' => true];
        $result = $provider->observe($settings, $provider->plan($settings, $this->row()), $receipt);
        self::assertSame('unconfirmed', $result['state']);
        self::assertSame('walmart_inventory_outcome_unknown', $result['code']);
        self::assertCount(2, $this->history);
    }

    private function settings(string $mode): array
    {
        return self::SETTINGS + ['listing' => ['mode' => $mode, 'spec_version' => self::VERSION, 'shipping_weight' => 1.5]];
    }

    private function row(): array
    {
        return [
            'id' => self::SKU, 'gtin' => '4006381333931', 'title' => 'Example Product', 'description' => 'An example product.',
            'image_link' => 'https://merchant.example.test/example.png', 'condition' => 'new',
            'availability' => 'in_stock', 'price' => '12.34 USD', 'quantity' => '2',
        ];
    }

    private function item(bool $published): array
    {
        return ['ItemResponse' => [[
            'sku' => self::SKU, 'mart' => 'WALMART_US', 'gtin' => self::GTIN, 'wpid' => self::WPID,
            'condition' => 'New', 'lifecycleStatus' => 'ACTIVE', 'publishedStatus' => $published ? 'PUBLISHED' : 'UNPUBLISHED',
            'price' => ['amount' => 12.34, 'currency' => 'USD'],
        ]]];
    }

    private function inventory(int $amount): array
    {
        return ['sku' => self::SKU, 'nodes' => [
            ['shipNode' => self::NODE, 'inputQty' => ['unit' => 'EACH', 'amount' => $amount]],
            ['shipNode' => '2000005050', 'inputQty' => ['unit' => 'EACH', 'amount' => 2]],
        ]];
    }

    private function processedFeed(): array
    {
        return ['feedId' => self::FEED, 'feedStatus' => 'PROCESSED', 'itemsReceived' => 1, 'itemsFailed' => 0, 'itemsSucceeded' => 1,
            'itemDetails' => ['itemIngestionStatus' => [['sku' => self::SKU, 'wpid' => self::WPID, 'ingestionStatus' => 'SUCCESS']]]];
    }

    private function schema(): array
    {
        return [
            '$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'object',
            'required' => ['MPItemFeedHeader', 'MPItem'],
            'properties' => [
                'MPItemFeedHeader' => ['$ref' => '#/definitions/header'],
                'MPItem' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['Item']], 'minItems' => 1],
            ],
            'definitions' => ['header' => ['type' => 'object', 'required' => ['businessUnit', 'version']]],
        ];
    }

    private function provider(Response ...$responses): Walmart
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Walmart(new Marketplace(new Http(new Client(['handler' => $stack]))));
    }

    private function missing(): Response
    {
        return new Response(404, ['Content-Type' => 'application/json'], '{"errors":[{"code":"ITEM_NOT_FOUND"}]}');
    }

    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
