<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Diagnostics;

use KramKit\ProductFeed\Console\Pilot as Command;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\App\State;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PilotTest extends TestCase
{
    private string $feed;
    private string $offers;
    private array $profile;
    private array $run;

    protected function setUp(): void
    {
        $this->feed = tempnam(sys_get_temp_dir(), 'feed-pilot-');
        $this->offers = tempnam(sys_get_temp_dir(), 'feed-pilot-');
        $stream = fopen($this->feed, 'wb');
        $writer = new Writer();
        $writer->open($stream, 'google', 'xml', 'Merchant sample', 'https://private.example.test/');
        $offer = $writer->write([
            'id' => 'PRIVATE-SKU-1',
            'title' => 'Example product',
            'description' => 'Example description',
            'link' => 'https://private.example.test/product',
            'image_link' => 'https://private.example.test/product.jpg',
            'availability' => 'in_stock',
            'condition' => 'new',
            'price' => '10.00 USD',
        ]);
        $writer->close();
        fclose($stream);
        file_put_contents($this->offers, json_encode($offer, JSON_THROW_ON_ERROR) . "\n");

        $this->profile = [
            'id' => '1234', 'published_id' => '9012', 'revision' => '7',
            'definition' => [
                'name' => 'PRIVATE-PROFILE', 'store_id' => 5678, 'channel' => 'google', 'format' => 'xml',
                'min_offers' => 1, 'min_percent' => 100, 'review_required' => 1, 'strict' => 1,
            ],
        ];
        $this->run = [
            'id' => '9012', 'profile_id' => '1234', 'revision' => '7', 'mode' => 'generate', 'status' => 'published',
            'finished_at' => gmdate('Y-m-d H:i:s', time() - 80),
            'summary' => [
                'store_id' => 5678, 'channel' => 'google', 'format' => 'xml', 'reason' => '', 'strict' => true,
                'full_at' => time() - 90, 'decision_at' => gmdate('Y-m-d H:i:s', time() - 70),
                'counts' => ['eligible' => 1, 'rejected' => 0, 'warnings' => 2, 'errors' => 0],
                'feed_hash' => hash_file('sha256', $this->feed), 'offers_hash' => hash_file('sha256', $this->offers),
            ],
        ];
    }

    protected function tearDown(): void
    {
        unlink($this->feed);
        unlink($this->offers);
    }

    public function testCommandChecksBothPublishedFilesAndAnonymizesOutput(): void
    {
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static fn($area, $work) => $work());
        $command = new CommandTester(new Command($state, $this->pilot()));
        self::assertSame(0, $command->execute(['id' => '1234']));
        $json = $command->getDisplay();
        $report = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('ready', $report['status']);
        self::assertSame('manual', $report['checks']['approval']);
        self::assertSame(1, $report['checks']['feed_rows']);
        self::assertSame(1, $report['checks']['snapshot_rows']);
        self::assertSame([], $report['blockers']);
        foreach (['1234', '5678', '9012', 'PRIVATE-PROFILE', 'PRIVATE-SKU-1', 'private.example.test', $this->feed] as $private) {
            self::assertStringNotContainsString($private, $json);
        }
    }

    public function testInactiveStoreAndUnapprovedPublicationAreBlocked(): void
    {
        self::assertSame('inactive_store_view', $this->pilot(false)->run(1234)['blockers'][0]['code']);
        unset($this->run['summary']['decision_at']);
        self::assertSame('publication_unapproved', $this->pilot()->run(1234)['blockers'][0]['code']);
    }

    public function testRunMustMatchTheCurrentRevisionAndHaveFreshFullData(): void
    {
        $this->run['revision'] = '6';
        self::assertSame('publication_scope_mismatch', $this->pilot()->run(1234)['blockers'][0]['code']);
        $this->run['revision'] = '7';
        $this->run['summary']['full_at'] = time() - 86401;
        self::assertSame('publication_stale', $this->pilot()->run(1234)['blockers'][0]['code']);
    }

    public function testStrictAuditAndConfiguredCoverageAreEnforced(): void
    {
        $this->run['summary']['counts']['errors'] = 1;
        self::assertSame('strict_audit_errors', $this->pilot()->run(1234)['blockers'][0]['code']);
        $this->run['summary']['counts']['errors'] = 0;
        $this->profile['definition']['quality_limits'] = 'brand=90';
        $this->run['summary']['quality'] = ['offers' => 1, 'valid' => ['brand' => 0], 'below' => []];
        self::assertSame('published_field_coverage_below_limit', $this->pilot()->run(1234)['blockers'][0]['code']);
    }

    public function testChangedArtifactsAndMalformedFeedAreBlocked(): void
    {
        file_put_contents($this->feed, '<truncated>', FILE_APPEND);
        self::assertSame('publication_checksum_mismatch', $this->pilot()->run(1234)['blockers'][0]['code']);
        $this->run['summary']['feed_hash'] = hash_file('sha256', $this->feed);
        self::assertSame('feed_syntax_or_count_invalid', $this->pilot()->run(1234)['blockers'][0]['code']);
    }

    public function testOfferSnapshotMustHaveThePublishedCountAndValidRecords(): void
    {
        file_put_contents($this->offers, '');
        $this->run['summary']['offers_hash'] = hash_file('sha256', $this->offers);
        self::assertSame('offer_snapshot_count_mismatch', $this->pilot()->run(1234)['blockers'][0]['code']);
        file_put_contents($this->offers, "{\"id\":\"unverified-private-sku\"}\n");
        $this->run['summary']['offers_hash'] = hash_file('sha256', $this->offers);
        self::assertSame('invalid_offer_snapshot', $this->pilot()->run(1234)['blockers'][0]['code']);
    }

    public function testAConcurrentPublicationChangeDoesNotPass(): void
    {
        $newProfile = array_replace($this->profile, ['published_id' => '9013']);
        self::assertSame('publication_changed', $this->pilot(true, $newProfile)->run(1234)['blockers'][0]['code']);
    }

    private function pilot(bool $active = true, ?array $final = null): Pilot
    {
        $profiles = $this->createMock(Profiles::class);
        $profiles->method('get')->with(1234)->willReturnOnConsecutiveCalls($this->profile, $final ?? $this->profile);
        $profiles->method('run')->with(9012)->willReturn($this->run);
        $artifacts = new class($this->feed, $this->offers) extends Artifacts {
            public function __construct(private readonly string $feed, private readonly string $offers)
            {
            }

            public function path(int $run, string $type): string
            {
                return match ($type) {
                    'feed.xml' => $this->feed,
                    'offers.jsonl' => $this->offers,
                };
            }
        };
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(5678);
        $store->method('getIsActive')->willReturn($active);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->with(5678)->willReturn($store);
        return new Pilot($profiles, $artifacts, $stores, new Verifier());
    }
}
