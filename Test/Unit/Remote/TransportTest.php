<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Remote;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Google;
use KramKit\ProductFeed\Model\Remote\GoogleAuth;
use KramKit\ProductFeed\Model\Remote\Http;
use KramKit\ProductFeed\Model\Remote\Meta;
use KramKit\ProductFeed\Model\Remote\Payload;
use KramKit\ProductFeed\Model\Remote\Upload;
use PHPUnit\Framework\TestCase;

class TransportTest extends TestCase
{
    private array $history = [];

    public function testGoogleUsesMerchantV1AndChecksProcessedProduct(): void
    {
        $sku = 'COAT/ÉU-007';
        $connection = $this->googleSettings();
        $payload = (new Payload())->build('google', $this->offer($sku));
        $this->assertSame(['amountMicros' => '12340000', 'currencyCode' => 'EUR'], $payload['price']);
        $this->assertSame('IN_STOCK', $payload['availability']);
        $http = $this->http(
            $this->json(200, ['name' => 'accounts/193/productInputs/input', 'offerId' => $sku]),
            $this->json(200, [
                'offerId' => $sku, 'dataSource' => 'accounts/193/dataSources/407', 'productAttributes' => $payload,
                'productStatus' => [
                    'destinationStatuses' => [['reportingContext' => 'FREE_LISTINGS', 'approvedCountries' => ['DE']]],
                    'itemLevelIssues' => [[
                        'code' => 'image_quality', 'severity' => 'DEMOTED', 'attribute' => 'image_link',
                        'description' => 'Sensitive description https://example.test/private?secret=hidden',
                    ]],
                ],
            ]),
            new Response(204)
        );
        $google = new Google($http, new GoogleAuth($http));
        $google->send($connection, $sku, $payload);
        $status = $google->observe($connection, $sku, $payload);
        $google->remove($connection, $sku);
        $this->assertSame('matches', $status['result']);
        $this->assertSame(1, $status['destinations'][0]['approved']);
        $this->assertSame(['code' => 'image_quality', 'severity' => 'DEMOTED', 'attribute' => 'image_link'], $status['issues'][0]);
        $this->assertSame('/products/v1/accounts/193/productInputs:insert', $this->history[0]['request']->getUri()->getPath());
        parse_str($this->history[0]['request']->getUri()->getQuery(), $params);
        $this->assertSame('accounts/193/dataSources/407', $params['dataSource']);
        $body = json_decode((string)$this->history[0]['request']->getBody(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame('en', $body['contentLanguage']);
        $this->assertSame('DE', $body['feedLabel']);
        $this->assertSame($sku, $body['offerId']);
        $encoded = rtrim(strtr(base64_encode('en~DE~' . $sku), '+/', '-_'), '=');
        $this->assertStringEndsWith('/products/' . $encoded, $this->history[1]['request']->getUri()->getPath());
        $this->assertStringEndsWith('/productInputs/' . $encoded, $this->history[2]['request']->getUri()->getPath());
        $this->assertSame('Bearer offline-token', $this->history[0]['request']->getHeaderLine('Authorization'));
    }

    public function testGoogleRefreshTokenAndPerformanceReportPaging(): void
    {
        $connection = $this->googleSettings();
        unset($connection['token_env']);
        $connection += [
            'client_id_env' => 'FEED_TEST_CLIENT_ID',
            'client_secret_env' => 'FEED_TEST_CLIENT_SECRET',
            'refresh_token_env' => 'FEED_TEST_REFRESH_TOKEN',
        ];
        putenv('FEED_TEST_CLIENT_ID=offline-client');
        putenv('FEED_TEST_CLIENT_SECRET=offline-secret');
        putenv('FEED_TEST_REFRESH_TOKEN=offline-refresh');
        try {
            $http = $this->http(
                $this->json(200, ['access_token' => 'new-offline-token', 'expires_in' => 3600]),
                $this->json(200, [
                    'results' => [['productPerformanceView' => [
                        'offerId' => 'COAT-9', 'marketingMethod' => 'ADS', 'impressions' => '125', 'clicks' => '5',
                        'clickThroughRate' => 0.04,
                    ]]],
                    'nextPageToken' => 'next',
                ]),
                $this->json(200, ['results' => [['productPerformanceView' => [
                    'offerId' => 'COAT-8', 'marketingMethod' => 'ORGANIC', 'impressions' => '100', 'clicks' => '2',
                ]]]])
            );
            $google = new Google($http, new GoogleAuth($http));
            $report = $google->insights($connection, '2026-11-01', '2026-11-30');
            $this->assertSame('merchant_account', $report['scope']);
            $this->assertSame('5', $report['rows'][0]['clicks']);
            $this->assertSame('COAT-8', $report['rows'][1]['sku']);
            $this->assertSame('oauth2.googleapis.com', $this->history[0]['request']->getUri()->getHost());
            $this->assertSame('/reports/v1/accounts/193/reports:search', $this->history[1]['request']->getUri()->getPath());
            $this->assertSame('Bearer new-offline-token', $this->history[2]['request']->getHeaderLine('Authorization'));
            $page = json_decode((string)$this->history[2]['request']->getBody(), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame('next', $page['pageToken']);
            $this->assertStringContainsString("date BETWEEN '2026-11-01' AND '2026-11-30'", $page['query']);
        } finally {
            putenv('FEED_TEST_CLIENT_ID');
            putenv('FEED_TEST_CLIENT_SECRET');
            putenv('FEED_TEST_REFRESH_TOKEN');
        }
    }

    public function testMetaUsesFeedStyleBatchAndKeepsRejectedSkuSeparate(): void
    {
        $connection = $this->metaSettings();
        $payload = (new Payload())->build('meta', $this->offer('COAT-7'));
        $http = $this->http(
            $this->json(200, ['handles' => ['handle-1']]),
            $this->json(200, ['data' => [['handle' => 'handle-1', 'status' => 'in progress']]]),
            $this->json(200, ['data' => [[
                'handle' => 'handle-1', 'status' => 'finished', 'errors_total_count' => 1,
                'errors' => [['id' => 'COAT-8', 'code' => 999, 'message' => 'private value']],
                'ids_of_invalid_requests' => ['COAT-8'],
                'warnings' => [['id' => 'COAT-7', 'code' => 101]],
            ]]]),
            $this->json(200, ['data' => [[
                'retailer_id' => 'COAT-7', 'availability' => 'in stock', 'price' => '1234', 'currency' => 'EUR',
                'review_status' => 'approved', 'visibility' => 'published',
            ]]])
        );
        $meta = new Meta($http);
        $send = $meta->send($connection, [
            ['method' => 'UPDATE', 'data' => $payload],
            ['method' => 'UPDATE', 'data' => array_replace($payload, ['id' => 'COAT-8'])],
        ]);
        $this->assertSame('handle-1', $send['handle']);
        $this->assertSame(['state' => 'pending'], $meta->poll($connection, 'handle-1'));
        $observed = $meta->poll($connection, 'handle-1');
        $this->assertSame(['COAT-8' => 'meta_999'], $observed['errors']);
        $this->assertSame(['COAT-7' => 'meta_101'], $observed['warnings']);
        $this->assertSame('matches', $meta->observe($connection, 'COAT-7', $payload)['result']);
        $this->assertSame('/v27.0/201/items_batch', $this->history[0]['request']->getUri()->getPath());
        parse_str((string)$this->history[0]['request']->getBody(), $form);
        $batch = json_decode($form['requests'], true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame('PRODUCT_ITEM', $form['item_type']);
        $this->assertSame('true', $form['allow_upsert']);
        $this->assertSame('COAT-7', $batch[0]['data']['id']);
        $this->assertSame('12.34 EUR', $batch[0]['data']['price']);
        $this->assertSame('', $batch[0]['data']['sale_price']);
        $this->assertStringNotContainsString('offline-token', $this->history[0]['request']->getUri()->getQuery());
    }

    public function testRateLimitAndRedirectAreSafeAndRetryableOnlyWhereAppropriate(): void
    {
        $http = $this->http(
            new Response(400, ['Retry-After' => '120'], '{"error":{"type":"OAuthException","code":80014,"message":"secret"}}'),
            new Response(302, ['Location' => 'http://example.test/next'])
        );
        try {
            (new Meta($http))->send($this->metaSettings(), [['method' => 'UPDATE', 'data' => $this->offer('COAT-9')]]);
            $this->fail('Expected a rate-limit failure.');
        } catch (Failure $failure) {
            $this->assertSame('meta_80014', $failure->getMessage());
            $this->assertTrue($failure->retryable);
            $this->assertTrue($failure->connectionWide);
            $this->assertSame(120, $failure->retryAfter);
            $this->assertNull($failure->nextAttempt(8));
        }
        try {
            $http->request('PUT', 'https://example.test/feed.csv', 'offline-token', ['body' => "sku\r\n"]);
            $this->fail('Expected a redirect failure.');
        } catch (Failure $failure) {
            $this->assertSame('remote_redirect', $failure->reason);
            $this->assertFalse($failure->retryable);
        }
        $this->assertFalse($this->history[1]['options']['allow_redirects']);
        $this->assertTrue($this->history[1]['options']['verify']);
    }

    public function testHttpsUploadStreamsTheVerifiedFormatToTheConfiguredPath(): void
    {
        $http = $this->http(new Response(204));
        $file = fopen('php://memory', 'w+');
        fwrite($file, "{\"id\":\"COAT-7\"}\n");
        rewind($file);
        try {
            (new Upload($http))->send([
                'type' => 'https', 'url' => 'https://example.test/feeds/{run}.{ext}', 'token_env' => 'FEED_TEST_ACCESS_TOKEN',
            ], $file, 72, 'jsonl');
            $request = $this->history[0]['request'];
            $this->assertSame('PUT', $request->getMethod());
            $this->assertSame('/feeds/72.jsonl', $request->getUri()->getPath());
            $this->assertSame('application/x-ndjson', $request->getHeaderLine('Content-Type'));
            $this->assertSame("{\"id\":\"COAT-7\"}\n", (string)$request->getBody());
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    protected function setUp(): void
    {
        putenv('FEED_TEST_ACCESS_TOKEN=offline-token');
    }

    protected function tearDown(): void
    {
        putenv('FEED_TEST_ACCESS_TOKEN');
    }

    private function http(Response ...$responses): Http
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Http(new Client(['handler' => $stack]));
    }

    private function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function googleSettings(): array
    {
        return [
            'name' => 'google-test', 'fingerprint' => 'test', 'account' => '193', 'source' => '407', 'language' => 'en',
            'label' => 'DE', 'token_env' => 'FEED_TEST_ACCESS_TOKEN',
        ];
    }

    private function metaSettings(): array
    {
        return ['version' => 'v27.0', 'catalog' => '201', 'token_env' => 'FEED_TEST_ACCESS_TOKEN'];
    }

    private function offer(string $sku): array
    {
        return [
            'id' => $sku, 'title' => 'Manteau beige', 'description' => 'Un manteau pour la mi-saison.',
            'link' => 'https://example.test/products/coat', 'image_link' => 'https://example.test/images/coat.jpg',
            'availability' => 'in_stock', 'condition' => 'new', 'price' => '12.34 EUR', 'item_group_id' => 'COAT',
        ];
    }
}
