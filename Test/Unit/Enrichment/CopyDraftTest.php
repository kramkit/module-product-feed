<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Enrichment;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Console\CopyDraft as Command;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Enrichment\CopyApi;
use KramKit\ProductFeed\Model\Enrichment\CopyDraft;
use KramKit\ProductFeed\Model\Enrichment\CopyFacts;
use KramKit\ProductFeed\Model\Enrichment\Suggestions;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CopyDraftTest extends TestCase
{
    private const CONFIG = ['KRAMKIT_FEED_OPENAI_KEY' => 'offline-copy-key', 'KRAMKIT_FEED_OPENAI_MODEL' => 'test-copy-model'];
    private const SKU = 'MERCHANT-SKU-91';
    private const OTHER_SKU = 'MERCHANT-SKU-92';

    private array $environment = [];
    private array $history = [];
    private string $path;
    private string $snapshot;

    protected function setUp(): void
    {
        foreach (self::CONFIG as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        $this->snapshot = tempnam(sys_get_temp_dir(), 'feed-evidence-');
        $this->path = $this->snapshot . '.csv';
        $first = [
            'id' => self::SKU, 'title' => 'Bottle tote', 'brand' => 'Example Brand', 'color' => 'Blue',
            'description' => 'Holds 12 bottles. Product reference REF-91. A handle helps with carrying. See https://merchant.example.test/product.',
            'mpn' => 'REF-91', 'link' => 'https://merchant.example.test/listing', 'gtin' => '4006381333931',
            'image_link' => 'https://merchant.example.test/photo.png', '_entity_id' => '584739',
            'price' => '432.17 USD', 'quantity' => '31265', 'cost_of_goods_sold' => '210.00 USD',
        ];
        $second = [
            'id' => self::OTHER_SKU, 'title' => 'Sac réutilisable', 'color' => 'Vert',
            'description' => '<script>alert("external");</script> Un sac pour les courses.',
            'size' => '=HYPERLINK("unsafe")',
        ];
        file_put_contents($this->snapshot, json_encode($first, JSON_THROW_ON_ERROR) . "\n"
            . json_encode($second, JSON_THROW_ON_ERROR) . "\n");
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        unlink($this->snapshot);
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testExplicitBatchDraftsApprovedTextAndUsesPrivateValidatedCsv(): void
    {
        $command = $this->command([$this->completed([
            ['item' => 0, 'title_order' => ['title', 'color'], 'description_sentences' => []],
            ['item' => 1, 'title_order' => ['brand', 'title'], 'description_sentences' => [0, 1]],
        ])]);
        self::assertSame(0, $command->execute($this->arguments([self::OTHER_SKU, self::SKU])));
        $summary = json_decode($command->getDisplay(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('drafted', $summary['status']);
        self::assertSame(2, $summary['suggestions']);
        self::assertSame(0600, fileperms($this->path) & 0777);
        $csv = file_get_contents($this->path);
        $supplement = new Supplement(['supplement_data' => $csv, 'channel' => 'google', 'supplement_mode' => 'override']);
        $copy = $supplement->apply(['id' => self::SKU]);
        self::assertSame('Example Brand – Bottle tote', $copy['title']);
        self::assertSame('Holds 12 bottles. A handle helps with carrying.', $copy['description']);
        self::assertSame('Sac réutilisable – Vert', $supplement->apply(['id' => self::OTHER_SKU])['title']);
        self::assertStringNotContainsString('<script>', $csv);

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.openai.com/v1/responses', (string)$request->getUri());
        self::assertSame('Bearer offline-copy-key', $request->getHeaderLine('Authorization'));
        $payload = json_decode((string)$request->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('test-copy-model', $payload['model']);
        self::assertFalse($payload['store']);
        self::assertTrue($payload['text']['format']['strict']);
        self::assertSame('json_schema', $payload['text']['format']['type']);
        foreach ([self::SKU, self::OTHER_SKU, 'REF-91', '584739', '4006381333931', '432.17', '31265', '210.00', 'https://',
            'offline-copy-key', '<script>', 'HYPERLINK'] as $discarded) {
            self::assertStringNotContainsString($discarded, $payload['input']);
        }
    }

    public function testConsentAndExistingPathAreCheckedBeforeNetworkAccess(): void
    {
        $command = $this->command();
        $arguments = $this->arguments([self::SKU]);
        unset($arguments['--send-to-openai']);
        self::assertSame(1, $command->execute($arguments));
        self::assertStringContainsString('--send-to-openai', $command->getDisplay());
        self::assertFileDoesNotExist($this->path);
        file_put_contents($this->path, 'existing file');
        self::assertSame(1, $command->execute($this->arguments([self::SKU])));
        self::assertSame('existing file', file_get_contents($this->path));
        self::assertSame([], $this->history);
    }

    public function testUnselectedWordingAndUnknownIndexesNeverReachTheCsv(): void
    {
        $responses = [
            $this->completed([['item' => 0, 'title_order' => ['title'], 'description_sentences' => [99]]]),
            $this->completed([['item' => 0, 'title_order' => ['title'], 'description_sentences' => [], 'description' => 'Holds 90 bottles.']]),
        ];
        $command = $this->command($responses);
        foreach (array_keys($responses) as $index) {
            self::assertSame(1, $command->execute($this->arguments([self::SKU])));
            self::assertStringNotContainsString('Holds 90 bottles', $command->getDisplay());
            self::assertFileDoesNotExist($this->path);
        }
        self::assertCount(2, $this->history);
    }

    public function testRefusalAndIncompleteOutputProduceNoFile(): void
    {
        $command = $this->command([
            $this->response(['status' => 'incomplete', 'output' => []]),
            $this->response(['status' => 'completed', 'output' => [[
                'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                'content' => [['type' => 'refusal', 'refusal' => 'Untrusted diagnostic text']],
            ]]]),
        ]);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            self::assertSame(1, $command->execute($this->arguments([self::SKU])));
            self::assertStringContainsString('No draft was written', $command->getDisplay());
            self::assertStringNotContainsString('Untrusted diagnostic text', $command->getDisplay());
            self::assertFileDoesNotExist($this->path);
        }
    }

    public function testAChangedPublicationCannotGetAStaleDraft(): void
    {
        $command = $this->command([
            $this->completed([['item' => 0, 'title_order' => ['title', 'color'], 'description_sentences' => []]]),
        ], 93);
        self::assertSame(1, $command->execute($this->arguments([self::SKU])));
        self::assertStringContainsString('publication changed', $command->getDisplay());
        self::assertFileDoesNotExist($this->path);
        self::assertCount(1, $this->history);
    }

    public function testUnpublishedSkuIsNeverSent(): void
    {
        $command = $this->command();
        self::assertSame(1, $command->execute($this->arguments(['UNKNOWN'])));
        self::assertStringContainsString('Every selected SKU', $command->getDisplay());
        self::assertSame([], $this->history);
        self::assertFileDoesNotExist($this->path);
    }

    private function command(array $responses = [], int $finalRun = 92): CommandTester
    {
        $profile = ['published_id' => 92, 'revision' => 3, 'definition' => ['channel' => 'google', 'format' => 'xml']];
        $calls = 0;
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('locked')->willReturnCallback(static function ($id, $work) use (&$calls, $profile, $finalRun) {
            $current = $calls++ === 0 ? $profile : array_replace($profile, ['published_id' => $finalRun]);
            return $work($current);
        });
        $profiles->method('run')->willReturn(['id' => 92, 'summary' => ['offers_hash' => hash_file('sha256', $this->snapshot)]]);
        $files = $this->createStub(Artifacts::class);
        $files->method('path')->willReturn($this->snapshot);
        $pilot = $this->createStub(Pilot::class);
        $pilot->method('run')->willReturn(['status' => 'ready']);
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static fn($area, $work) => $work());
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $api = new CopyApi(new Http(new Client(['handler' => $stack])));
        $drafts = new CopyDraft($profiles, $files, $pilot, new CopyFacts(new Suggestions()), $api);
        return new CommandTester(new Command($state, $drafts));
    }

    private function arguments(array $skus): array
    {
        return ['id' => '12', '--sku' => $skus, '--file' => $this->path, '--send-to-openai' => true];
    }

    private function completed(array $selections): Response
    {
        return $this->response(['status' => 'completed', 'output' => [
            ['type' => 'reasoning'],
            ['type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [[
                'type' => 'output_text', 'text' => json_encode(['selections' => $selections], JSON_THROW_ON_ERROR),
            ]]],
        ]]);
    }

    private function response(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
