<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\GoogleInventory;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Console\Inventory as Command;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\GoogleInventory\Client;
use KramKit\ProductFeed\Model\GoogleInventory\Inventory;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\GoogleAuth;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class InventoryTest extends TestCase
{
    private const SKU = 'KIT/É~27';
    private const LOCATION = 'Store5';
    private const BASE = 'https://merchantapi.googleapis.com';
    private const TOKEN_ENV = 'KRAMKIT_TEST_INVENTORY_TOKEN';
    private const TOKEN = 'offline-inventory-private-token';

    private array $history = [];
    private array $locks = [];
    private array $profile;
    private array $run;
    private string $directory;
    private Artifacts $artifacts;
    private string|false $previousToken;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . bin2hex(random_bytes(16));
        $this->previousToken = getenv(self::TOKEN_ENV);
        putenv(self::TOKEN_ENV . '=' . self::TOKEN);
        $directories = $this->createStub(DirectoryList::class);
        $directories->method('getPath')->willReturn($this->directory);
        $this->artifacts = new Artifacts($directories);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/kramkit_product_feed/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory . '/kramkit_product_feed');
            rmdir($this->directory);
        }
        putenv(self::TOKEN_ENV . ($this->previousToken === false ? '' : '=' . $this->previousToken));
    }

    public function testLocalApplyConfirmsReviewedCommandAndVerifiesPagedReadback(): void
    {
        $this->publish('local', [
            'availability' => 'limited_availability', 'quantity' => '2', 'price' => '27.00 EUR',
            'sale_price' => '25.80 EUR', 'sale_price_effective_date' => '2026-12-24T17:35:00+02:00/2026-12-31T17:35:00+02:00',
            'pickup_method' => 'reserve', 'pickup_sla' => '2-day',
        ]);
        $expected = [
            'availability' => 'LIMITED_AVAILABILITY',
            'price' => ['amountMicros' => '27000000', 'currencyCode' => 'EUR'],
            'salePrice' => ['amountMicros' => '25800000', 'currencyCode' => 'EUR'],
            'salePriceEffectiveDate' => ['startTime' => '2026-12-24T15:35:00Z', 'endTime' => '2026-12-31T15:35:00Z'],
            'quantity' => '2', 'pickupMethod' => 'RESERVE', 'pickupSla' => 'TWO_DAY',
        ];

        $tester = $this->command([
            $this->parent(), $this->reply([]), $this->resource('local', $expected),
            $this->reply(['localInventories' => [['storeCode' => 'AnotherStore']], 'nextPageToken' => 'offline-page-token']),
            $this->reply(['localInventories' => [$this->inventory('local', array_reverse($expected, true))]]),
        ]);
        $plan = $this->plan($tester);
        self::assertSame($expected, $plan['attributes']);
        self::assertSame([], $this->history);
        self::assertSame([], $this->locks);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('verified', $this->report($tester)['status']);
        self::assertTrue($this->report($tester)['submitted']);
        self::assertSame(['GET', 'GET', 'POST', 'GET', 'GET'], array_map(
            static fn(array $row): string => $row['request']->getMethod(),
            $this->history
        ));
        $parent = '/accounts/193/products/' . $this->encoded();
        self::assertSame(self::BASE . '/products/v1' . $parent, (string)$this->history[0]['request']->getUri());
        $request = $this->history[2]['request'];
        self::assertSame(self::BASE . '/inventories/v1' . $parent . '/localInventories:insert', (string)$request->getUri());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame(['storeCode' => self::LOCATION, 'localInventoryAttributes' => $expected],
            json_decode((string)$request->getBody(), true, 16, JSON_THROW_ON_ERROR));
        parse_str($this->history[4]['request']->getUri()->getQuery(), $query);
        self::assertSame(['pageSize' => '250', 'pageToken' => 'offline-page-token'], $query);
        self::assertSame('lock', $this->locks[0][0]);
        self::assertSame(['unlock', $this->locks[0][1]], $this->locks[1]);
        self::assertStringNotContainsString(self::TOKEN, $tester->getDisplay());
        self::assertStringNotContainsString('offline-page-token', $tester->getDisplay());
        self::assertStringNotContainsString($this->directory, $tester->getDisplay());
        self::assertStringNotContainsString('/accounts/193/', $tester->getDisplay());
    }

    public function testRegionalInsertAndLaterVerificationNeverResubmit(): void
    {
        $expected = ['availability' => 'OUT_OF_STOCK', 'price' => ['amountMicros' => '12000000', 'currencyCode' => 'EUR']];
        $this->publish('regional', ['availability' => 'out_of_stock', 'price' => '12 EUR']);
        $tester = $this->command([
            $this->parent(), $this->reply([]), $this->resource('regional', $expected), $this->reply([]),
            $this->parent(), $this->reply(['regionalInventories' => [$this->inventory('regional', $expected)]]),
        ]);
        $plan = $this->plan($tester);
        self::assertArrayNotHasKey('quantity', $plan['attributes']);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('pending_readback', $this->report($tester)['status']);
        self::assertTrue($this->report($tester)['submitted']);
        $insert = $this->history[2]['request'];
        self::assertStringEndsWith('/regionalInventories:insert', $insert->getUri()->getPath());
        self::assertSame(['region' => self::LOCATION, 'regionalInventoryAttributes' => $expected],
            json_decode((string)$insert->getBody(), true, 16, JSON_THROW_ON_ERROR));

        $tester->execute($this->args(['--verify' => true, '--confirm-run' => '12']));
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('verified', $this->report($tester)['status']);
        self::assertFalse($this->report($tester)['submitted']);
        self::assertSame(['GET', 'GET', 'POST', 'GET', 'GET', 'GET'], array_map(
            static fn(array $row): string => $row['request']->getMethod(),
            $this->history
        ));
    }

    public function testLocalPlanDoesNotInferQuantityAndSkipsAnAlreadyVerifiedWrite(): void
    {
        $expected = ['availability' => 'IN_STOCK'];
        $this->publish('local', ['availability' => 'in_stock']);
        $tester = $this->command([
            $this->parent(), $this->reply(['localInventories' => [$this->inventory('local', $expected)]]),
        ]);
        $plan = $this->plan($tester);
        self::assertSame($expected, $plan['attributes']);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame(0, $tester->getStatusCode());
        self::assertFalse($this->report($tester)['submitted']);
        self::assertCount(2, $this->history);
    }

    public function testMissingOptInWrongApprovalAndTamperedPublicationBlockBeforeHttp(): void
    {
        $this->publish('local', ['availability' => 'out_of_stock', 'quantity' => '0']);
        $disabled = $this->command([], false);
        $disabled->execute($this->args());
        self::assertSame('inventory_connection_not_enabled', $this->report($disabled)['code']);

        $tester = $this->command();
        $plan = $this->plan($tester);
        foreach ([
            'inventory_confirmation_required' => ['--confirm-sku' => 'AnotherSKU'],
            'inventory_publication_changed' => ['--confirm-run' => '11'],
            'inventory_plan_changed' => ['--confirm-plan' => str_repeat('a', 64)],
        ] as $code => $options) {
            $tester->execute($this->args($options + $this->approval($plan)));
            self::assertSame(1, $tester->getStatusCode());
            self::assertSame($code, $this->report($tester)['code']);
        }
        file_put_contents($this->artifacts->path(12, 'offers.jsonl'), "\n", FILE_APPEND);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame('inventory_pilot_not_ready', $this->report($tester)['code']);
        self::assertSame([], $this->history);
    }

    public function testProtectsAnyUnmanagedRemoteFieldsAndRejectsTheWrongProductSource(): void
    {
        $this->publish('local', ['availability' => 'out_of_stock']);
        $tester = $this->command([
            $this->parent(),
            $this->reply(['localInventories' => [$this->inventory('local', [
                'availability' => 'IN_STOCK', 'localShippingLabel' => 'private-provider-field',
            ])]]),
            $this->parent('accounts/193/dataSources/999'),
        ]);
        $plan = $this->plan($tester);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame('inventory_unmanaged_remote_fields', $this->report($tester)['code']);
        self::assertStringNotContainsString('private-provider-field', $tester->getDisplay());
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame('inventory_parent_source_mismatch', $this->report($tester)['code']);
        self::assertSame(['GET', 'GET', 'GET'], array_map(
            static fn(array $row): string => $row['request']->getMethod(),
            $this->history
        ));
    }

    public function testRejectsAmbiguousInventorySelectionAndImplicitStock(): void
    {
        $this->publish('regional', ['availability' => 'in_stock', 'price' => '10 EUR'], explicitStock: false);
        $tester = $this->command();
        $tester->execute($this->args());
        self::assertSame('inventory_availability_requires_location_mapping', $this->report($tester)['code']);

        $this->publish('local', ['availability' => 'in_stock'], rows: 2);
        $tester->execute($this->args());
        self::assertSame('duplicate_inventory_offer', $this->report($tester)['code']);
        self::assertSame([], $this->history);
    }

    public function testReadbackTransportDenialNeverReportsSuccessOrLeaksResponseContent(): void
    {
        $attributes = ['availability' => 'IN_STOCK'];
        $this->publish('local', ['availability' => 'in_stock']);
        $tester = $this->command([
            $this->parent(), $this->reply([]), $this->resource('local', $attributes),
            $this->reply(['error' => ['code' => 403, 'message' => 'private-response-credential']], 403),
        ]);
        $plan = $this->plan($tester);
        $tester->execute($this->args($this->approval($plan)));
        $result = $this->report($tester);
        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('pending_readback', $result['status']);
        self::assertSame('http_403', $result['code']);
        self::assertStringNotContainsString('private-response-credential', $tester->getDisplay());
    }

    public function testWrongInventoryAccountCannotAuthorizeAnInsert(): void
    {
        $this->publish('local', ['availability' => 'in_stock']);
        $tester = $this->command([
            $this->parent(),
            $this->reply(['localInventories' => [
                ['account' => '999'] + $this->inventory('local', ['availability' => 'OUT_OF_STOCK']),
            ]]),
        ]);
        $plan = $this->plan($tester);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('inventory_response_scope_mismatch', $this->report($tester)['code']);
        self::assertSame(['GET', 'GET'], array_map(
            static fn(array $row): string => $row['request']->getMethod(),
            $this->history
        ));
    }

    public function testMissingCredentialsLeaveTheOfflinePlanAvailable(): void
    {
        putenv(self::TOKEN_ENV);
        $this->publish('local', ['availability' => 'in_stock']);
        $tester = $this->command();
        $plan = $this->plan($tester);
        $tester->execute($this->args($this->approval($plan)));
        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('credential_unavailable', $this->report($tester)['code']);
        self::assertStringNotContainsString(self::TOKEN_ENV, $tester->getDisplay());
        self::assertSame([], $this->history);
    }

    private function publish(string $kind, array $row, bool $explicitStock = true, int $rows = 1): void
    {
        $format = $kind === 'local' ? 'tsv' : 'xml';
        $channel = 'google_' . $kind . '_inventory';
        $field = $kind === 'local' ? 'store_code' : 'region_id';
        $definition = [
            'store_id' => 3, 'channel' => $channel, 'format' => $format,
            'layout' => '', 'review_required' => 1, 'strict' => 1,
            'mapping' => ['availability' => $explicitStock ? 'location_stock' : '', 'quantity' => 'location_quantity'],
        ];
        $this->profile = ['id' => '4', 'revision' => '3', 'published_id' => '12', 'definition' => $definition];
        $feedPath = $this->artifacts->path(12, 'feed.' . $format);
        $offersPath = $this->artifacts->path(12, 'offers.jsonl');
        if (!is_dir(dirname($feedPath))) {
            mkdir(dirname($feedPath), 0700, true);
        }
        $feed = fopen($feedPath, 'wb');
        $offers = fopen($offersPath, 'wb');
        try {
            $writer = new Writer();
            $writer->open($feed, $channel, $format, 'Inventory sample', 'https://shop.example/');
            for ($index = 0; $index < $rows; $index++) {
                $canonical = $writer->write(['id' => self::SKU, $field => self::LOCATION] + $row);
                fwrite($offers, json_encode($canonical, JSON_THROW_ON_ERROR) . "\n");
            }
            $writer->close();
        } finally {
            fclose($feed);
            fclose($offers);
        }
        $this->run = [
            'id' => '12', 'profile_id' => '4', 'revision' => '3', 'mode' => 'generate', 'status' => 'published',
            'finished_at' => gmdate('Y-m-d H:i:s', time() - 60),
            'summary' => [
                'store_id' => 3, 'channel' => $channel, 'format' => $format, 'reason' => '', 'strict' => true,
                'full_at' => time() - 120, 'decision_at' => gmdate('Y-m-d H:i:s', time() - 45),
                'counts' => ['eligible' => $rows, 'rejected' => 0, 'warnings' => 0, 'errors' => 0],
                'feed_hash' => hash_file('sha256', $feedPath), 'offers_hash' => hash_file('sha256', $offersPath),
            ],
        ];
    }

    private function command(array $responses = [], bool $enabled = true): CommandTester
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));
        $http = new Http(new Guzzle(['handler' => $handler]));
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn(['catalog' => [
            'enabled' => true, 'automatic' => true, 'type' => 'google', 'profile_id' => 2,
            'account' => '193', 'source' => '407', 'language' => 'en', 'label' => 'EU',
            'token_env' => self::TOKEN_ENV,
            'inventory_writes' => $enabled ? [4 => [self::LOCATION]] : [],
        ]]);
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('get')->willReturnCallback(fn(): array => $this->profile);
        $profiles->method('run')->willReturnCallback(fn(): array => $this->run);
        $profiles->method('locked')->willReturnCallback(fn(int $id, callable $work): mixed => $work($this->profile));
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturnCallback(function (string $key): bool {
            $this->locks[] = ['lock', $key];
            return true;
        });
        $locks->method('unlock')->willReturnCallback(function (string $key): bool {
            $this->locks[] = ['unlock', $key];
            return true;
        });
        $service = new Inventory($profiles, $this->artifacts, new Pilot($profiles, $this->artifacts, $stores, new Verifier()),
            new Connection($config), $locks, new Client($http, new GoogleAuth($http)));
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static fn($area, $work) => $work());
        return new CommandTester(new Command($state, $service));
    }

    private function args(array $options = []): array
    {
        return $options + ['profile' => '4', 'connection' => 'catalog', 'sku' => self::SKU, 'location' => self::LOCATION];
    }

    private function approval(array $plan): array
    {
        return ['--apply' => true, '--confirm-run' => '12', '--confirm-sku' => self::SKU,
            '--confirm-plan' => $plan['approval_sha256']];
    }

    private function plan(CommandTester $tester): array
    {
        $tester->execute($this->args());
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $plan = $this->report($tester);
        self::assertSame('planned', $plan['status']);
        return $plan;
    }

    private function report(CommandTester $tester): array
    {
        return json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR);
    }

    private function parent(string $source = 'accounts/193/dataSources/407'): Response
    {
        return $this->reply(['offerId' => self::SKU, 'contentLanguage' => 'en', 'feedLabel' => 'EU', 'dataSource' => $source]);
    }

    private function inventory(string $kind, array $attributes): array
    {
        $collection = $kind === 'local' ? 'localInventories' : 'regionalInventories';
        $key = $kind === 'local' ? 'storeCode' : 'region';
        return [
            'name' => 'accounts/193/products/en~EU~' . self::SKU . '/' . $collection . '/' . self::LOCATION,
            'base64EncodedName' => 'accounts/193/products/' . $this->encoded() . '/' . $collection . '/' . self::LOCATION,
            'account' => '193', $key => self::LOCATION, $kind . 'InventoryAttributes' => $attributes,
        ];
    }

    private function resource(string $kind, array $attributes): Response
    {
        return $this->reply($this->inventory($kind, $attributes));
    }

    private function reply(array $data, int $status = 200): Response
    {
        return new Response($status, [], json_encode((object)$data, JSON_THROW_ON_ERROR));
    }

    private function encoded(): string
    {
        return rtrim(strtr(base64_encode('en~EU~' . self::SKU), '+/', '-_'), '=');
    }
}
