<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Classification;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Classification\Reranker;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class RerankerTest extends TestCase
{
    private array $requests = [];
    private array $environment = [];

    protected function setUp(): void
    {
        foreach ([
            'KRAMKIT_FEED_AI_PROVIDER' => 'openai',
            'KRAMKIT_FEED_OPENAI_KEY' => 'offline-key',
            'KRAMKIT_FEED_OPENAI_MODEL' => 'offline-model',
        ] as $key => $value) {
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

    public function testOneStructuredRequestCanSelectAnAllowedIdOrAbstain(): void
    {
        $reranker = $this->reranker($this->responseWithContent(['type' => 'output_text', 'text' => '{"choices":["27",null]}']));
        $items = $this->items();
        self::assertSame(['27', null], $reranker->choose($items));
        self::assertCount(1, $this->requests);
        $request = $this->requests[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.openai.com/v1/responses', (string)$request->getUri());
        $body = json_decode((string)$request->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertFalse($body['store']);
        self::assertTrue($body['text']['format']['strict']);
        self::assertSame(['items' => $items], json_decode($body['input'], true, 16, JSON_THROW_ON_ERROR));
        self::assertFalse($this->requests[0]['options']['allow_redirects']);
    }

    public function testInventedIdsCrossOfferIdsRefusalsAndIncompleteOutputFail(): void
    {
        $reranker = $this->reranker(
            $this->responseWithContent(['type' => 'output_text', 'text' => '{"choices":["999",null]}']),
            $this->responseWithContent(['type' => 'output_text', 'text' => '{"choices":["54",null]}']),
            $this->responseWithContent(['type' => 'refusal', 'refusal' => 'private refusal details']),
            $this->responseWithContent(['type' => 'output_text', 'text' => '{"choices":["27",null]}'], 'incomplete')
        );
        foreach (range(1, 4) as $attempt) {
            try {
                $reranker->choose($this->items());
                self::fail('Expected the category response to be rejected.');
            } catch (LocalizedException $error) {
                self::assertSame('OpenAI did not return valid category choices. No suggestions were written.', $error->getMessage());
            }
        }
        self::assertCount(4, $this->requests);
    }

    public function testMerchantProviderCannotBeUsedForCategoryReranking(): void
    {
        putenv('KRAMKIT_FEED_AI_PROVIDER=merchant');
        try {
            $this->reranker()->choose($this->items());
            self::fail('Expected an explicit OpenAI provider.');
        } catch (LocalizedException) {
            self::assertSame([], $this->requests);
        }
    }

    public function testDisallowedFactsNeverEnterTheProviderRequest(): void
    {
        $items = $this->items();
        $items[0]['sku'] = 'private-example';
        try {
            $this->reranker()->choose($items);
            self::fail('Expected the outgoing SKU to be rejected.');
        } catch (LocalizedException) {
            self::assertSame([], $this->requests);
        }
    }

    private function reranker(Response ...$responses): Reranker
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        return new Reranker(new Http(new Client(['handler' => $stack])));
    }

    private function responseWithContent(array $content, string $state = 'completed'): Response
    {
        return new Response(200, [], json_encode([
            'status' => $state,
            'output' => [['type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [$content]]],
        ], JSON_THROW_ON_ERROR));
    }

    private function items(): array
    {
        return [
            ['title' => 'Pump', 'product_type' => '', 'candidates' => [
                ['id' => '27', 'path' => 'Sports > Pumps'], ['id' => '36', 'path' => 'Garden > Pumps'],
            ]],
            ['title' => 'Chairs', 'product_type' => '', 'candidates' => [
                ['id' => '54', 'path' => 'Home > Chairs'], ['id' => '68', 'path' => 'Garden > Chairs'],
            ]],
        ];
    }
}
