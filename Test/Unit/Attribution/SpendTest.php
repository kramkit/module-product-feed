<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Attribution;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Attribution\Spend;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class SpendTest extends TestCase
{
    private const FROM = '2026-01-01';
    private const TO = '2026-01-31';
    private const TOKEN_ENV = 'KRAMKIT_ATTRIBUTION_TEST_AD_TOKEN';

    protected function setUp(): void
    {
        putenv(self::TOKEN_ENV . '=test-reporting-token');
    }

    protected function tearDown(): void
    {
        putenv(self::TOKEN_ENV);
    }

    public function testReadsExactlyOneCampaignForTheRequestedClosedUtcDates(): void
    {
        $history = [];
        $service = $this->service($history, [$this->account(), $this->insights()]);
        self::assertSame(
            ['amount' => '123.45', 'currency' => 'USD', 'store_id' => 3],
            $service->fetch('winter-ads', 12, null, self::FROM, self::TO)
        );
        self::assertCount(2, $history);
        self::assertSame('/v27.0/act_246', $history[0]['request']->getUri()->getPath());
        self::assertSame('/v27.0/357/insights', $history[1]['request']->getUri()->getPath());
        foreach ($history as $call) {
            $request = $call['request'];
            self::assertSame('graph.facebook.com', $request->getUri()->getHost());
            self::assertSame('https', $request->getUri()->getScheme());
            self::assertSame('GET', $request->getMethod());
            self::assertSame('Bearer test-reporting-token', $request->getHeaderLine('Authorization'));
            self::assertStringNotContainsString('test-reporting-token', (string)$request->getUri());
        }
        parse_str($history[1]['request']->getUri()->getQuery(), $query);
        self::assertSame('campaign', $query['level']);
        self::assertSame('all_days', $query['time_increment']);
        self::assertSame(['since' => self::FROM, 'until' => self::TO], json_decode($query['time_range'], true));
    }

    public function testRejectsWrongStoreBeforeCallingMeta(): void
    {
        $history = [];
        $service = $this->service($history, []);
        try {
            $service->fetch('winter-ads', 12, 4, self::FROM, self::TO);
            self::fail('The other store must not receive spend.');
        } catch (LocalizedException) {
            self::assertSame([], $history);
        }
    }

    public function testRejectsDatesBeforeCampaignAssignment(): void
    {
        $history = [];
        try {
            $this->service($history, [])->fetch('winter-ads', 12, null, '2025-12-31', self::TO);
            self::fail('Days before the campaign assignment must not be fetched.');
        } catch (LocalizedException) {
            self::assertSame([], $history);
        }
    }

    public function testRejectsASourceWithADifferentStoreBaseCurrency(): void
    {
        $history = [];
        try {
            $this->service($history, [], 'EUR')->fetch('winter-ads', 12, null, self::FROM, self::TO);
            self::fail('The mismatched currency must not be fetched.');
        } catch (LocalizedException) {
            self::assertSame([], $history);
        }
    }

    public function testRejectsNonUtcAccountsBeforeReadingInsights(): void
    {
        $history = [];
        $service = $this->service($history, [$this->account(['timezone_name' => 'Europe/London'])]);
        try {
            $service->fetch('winter-ads', 12, null, self::FROM, self::TO);
            self::fail('A non-UTC account must not be used.');
        } catch (LocalizedException) {
            self::assertCount(1, $history);
        }
    }

    public function testRejectsMissingPartialAndAmbiguousSpendResponses(): void
    {
        $bad = [
            ['data' => []],
            $this->insights(['date_start' => '2026-01-02']),
            $this->insights(['account_currency' => 'EUR']),
            $this->insights(['campaign_id' => '358']),
            $this->insights(['spend' => null]),
            $this->insights() + ['paging' => ['next' => 'https://external.example/collect']],
        ];
        foreach ($bad as $response) {
            $history = [];
            try {
                $this->service($history, [$this->account(), $response])->fetch('winter-ads', 12, null, self::FROM, self::TO);
                self::fail('An incomplete report was accepted.');
            } catch (LocalizedException) {
                self::assertCount(2, $history);
            }
        }
    }

    private function service(array &$history, array $responses, string $storeCurrency = 'USD'): Spend
    {
        $settings = [
            'enabled' => true, 'type' => 'meta', 'profile_id' => 12, 'store_id' => 3,
            'account_id' => '246', 'campaign_id' => '357', 'currency' => 'USD', 'token_env' => self::TOKEN_ENV,
            'first_day_utc' => self::FROM,
        ];
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnMap([
            [Config::ROOT . '/enabled', null, true],
            [Config::ROOT . '/signing_key', null, str_repeat('12', 32)],
            [Config::ROOT . '/stores/3', null, ['consent_cookie' => 'marketing', 'consent_value' => 'yes']],
            [Config::ROOT . '/spend_sources', null, ['winter-ads' => $settings]],
        ]);
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('get')->willReturn([
            'published_id' => 50, 'revision' => 3, 'definition' => ['store_id' => 3, 'attribution_enabled' => 1, 'utm_id' => '357'],
        ]);
        $profiles->method('run')->willReturn(['profile_id' => 12, 'revision' => 3, 'status' => 'published']);
        $stack = HandlerStack::create(new MockHandler(array_map(
            static fn(array $body): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode($body)),
            $responses
        )));
        $stack->push(Middleware::history($history));
        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn($storeCurrency);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return new Spend(
            $deployment, new Config($deployment), $profiles, $stores, new Http(new Client(['handler' => $stack]))
        );
    }

    private function account(array $fields = []): array
    {
        return $fields + ['account_id' => '246', 'currency' => 'USD', 'timezone_name' => 'Etc/UTC', 'timezone_offset_hours_utc' => 0];
    }

    private function insights(array $fields = []): array
    {
        return ['data' => [$fields + [
            'account_id' => '246', 'campaign_id' => '357', 'account_currency' => 'USD',
            'date_start' => self::FROM, 'date_stop' => self::TO, 'spend' => '123.45',
        ]]];
    }
}
