<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Enrichment;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Enrichment\AiTitles;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class AiTitlesTest extends TestCase
{
    private array $environment;

    protected function setUp(): void
    {
        $this->environment = [
            'KRAMKIT_FEED_AI_PROVIDER' => getenv('KRAMKIT_FEED_AI_PROVIDER'),
            'KRAMKIT_FEED_OPENAI_KEY' => getenv('KRAMKIT_FEED_OPENAI_KEY'),
            'KRAMKIT_FEED_OPENAI_MODEL' => getenv('KRAMKIT_FEED_OPENAI_MODEL'),
            'KRAMKIT_FEED_AI_URL' => getenv('KRAMKIT_FEED_AI_URL'),
            'KRAMKIT_FEED_AI_TOKEN' => getenv('KRAMKIT_FEED_AI_TOKEN'),
        ];
        putenv('KRAMKIT_FEED_AI_PROVIDER=merchant');
        putenv('KRAMKIT_FEED_AI_URL=https://suggest.example.test/rank');
        putenv('KRAMKIT_FEED_AI_TOKEN=test-token');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testMerchantEndpointRanksOnlySubmittedFacts(): void
    {
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"orders":[["brand","title"]]}')]));
        $stack->push(Middleware::history($requests));
        $ai = new AiTitles(new Client(['handler' => $stack]));
        $facts = [['title' => 'Classic cotton T-shirt', 'brand' => 'Étoile']];
        self::assertSame([['brand', 'title']], $ai->order($facts));
        $request = $requests[0]['request'];
        self::assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        self::assertSame('https://suggest.example.test/rank', (string)$request->getUri());
        self::assertSame(['items' => $facts], json_decode((string)$request->getBody(), true, 8, JSON_THROW_ON_ERROR));
        self::assertFalse($requests[0]['options']['allow_redirects']);
    }

    public function testRejectsUnboundedOrUnrecognizedOutput(): void
    {
        $bodies = [
            str_repeat('x', 16385),
            '{"orders":[["brand","title"]]}',
            '{"orders":[["title","title"]]}',
            '{"orders":[["color"]]}',
            '{"orders":[[],[]]}',
        ];
        foreach ($bodies as $body) {
            $stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
            $ai = new AiTitles(new Client(['handler' => $stack]));
            try {
                $ai->order([['title' => 'Top', 'color' => 'Blue']]);
                self::fail('Expected the invalid ranking response to fail.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testOpenAiRouteIsOptInAndRejectsIncompleteRefusedOrInventedOutput(): void
    {
        putenv('KRAMKIT_FEED_AI_PROVIDER=openai');
        putenv('KRAMKIT_FEED_OPENAI_KEY=example-test-value');
        putenv('KRAMKIT_FEED_OPENAI_MODEL=example');
        $requests = [];
        $response = static fn(array $content, string $status = 'completed') => new Response(200, [], json_encode([
            'status' => $status, 'output' => [
                ['type' => 'reasoning'],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [$content]],
            ],
        ]));
        $stack = HandlerStack::create(new MockHandler([
            $response(['type' => 'output_text', 'text' => '{"orders":[["title","size"]]}']),
            $response(['type' => 'refusal', 'refusal' => 'Cannot rank these items.']),
            $response(['type' => 'output_text', 'text' => '{"orders":[["title"]]}'], 'incomplete'),
            $response(['type' => 'output_text', 'text' => '{"orders":[["title","brand"]]}']),
        ]));
        $stack->push(Middleware::history($requests));
        $ai = new AiTitles(new Client(['handler' => $stack]));
        $facts = [['title' => 'Chemise', 'size' => 'M']];
        self::assertSame([['title', 'size']], $ai->order($facts));
        $request = $requests[0]['request'];
        self::assertSame('https://api.openai.com/v1/responses', (string)$request->getUri());
        self::assertSame('Bearer example-test-value', $request->getHeaderLine('Authorization'));
        $body = json_decode((string)$request->getBody(), true, 24, JSON_THROW_ON_ERROR);
        self::assertFalse($body['store']);
        self::assertTrue($body['text']['format']['strict']);
        self::assertSame(['items' => $facts], json_decode($body['input'], true, 8, JSON_THROW_ON_ERROR));
        foreach ([$facts, $facts, $facts, [['title' => 'Chemise', 'sku' => 'private']]] as $items) {
            try {
                $ai->order($items);
                self::fail('Accepted an invalid title ranking.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        self::assertCount(4, $requests);
    }

    public function testInvalidServiceUrlFailsBeforeSending(): void
    {
        putenv('KRAMKIT_FEED_AI_PROVIDER=merchant');
        putenv('KRAMKIT_FEED_AI_URL=https://token@suggest.example.test/rank');
        $ai = new AiTitles(new Client(['handler' => HandlerStack::create(new MockHandler())]));
        $this->expectException(LocalizedException::class);
        $ai->order([['title' => 'Top', 'color' => 'Blue']]);
    }
}
