<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Diagnostics;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Console\Doctor as DoctorCommand;
use KramKit\ProductFeed\Model\Diagnostics\CatalogProbe;
use KramKit\ProductFeed\Model\Diagnostics\Doctor;
use KramKit\ProductFeed\Model\Diagnostics\Readiness;
use KramKit\ProductFeed\Model\Enrichment\AiTitles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\GoogleAuth;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DoctorTest extends TestCase
{
    private array $environment = [];
    private array $requests = [];

    protected function setUp(): void
    {
        foreach ([
            'KRAMKIT_FEED_AI_PROVIDER' => 'merchant',
            'KRAMKIT_FEED_AI_URL' => 'https://merchant.example.test/private-ranking',
            'KRAMKIT_FEED_AI_TOKEN' => 'test-merchant-token',
            'KRAMKIT_FEED_OPENAI_MODEL' => 'test-model',
            'KRAMKIT_FEED_OPENAI_KEY' => 'test-openai-key',
            'FEED_DOCTOR_TEST_TOKEN' => 'test-remote-token',
            'FEED_DOCTOR_TEST_CLIENT_ID' => 'test-client-id',
            'FEED_DOCTOR_TEST_CLIENT_SECRET' => 'test-client-secret',
            'FEED_DOCTOR_TEST_REFRESH_TOKEN' => 'test-refresh-token',
            'FEED_DOCTOR_TEST_KEY_FILE' => 'private-key-file',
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

    public function testDefaultCommandReportsLocalSetupAndMasksDeploymentDetails(): void
    {
        $doctor = $this->doctor($this->connections() + [
            'file-target' => [
                'enabled' => true, 'type' => 'https', 'profile_id' => 3,
                'url' => 'https://files.example.test/private-destination',
            ],
            'ssh-target' => [
                'enabled' => true, 'type' => 'sftp', 'profile_id' => 4, 'host' => 'ssh.example.test',
                'path' => '/private/{run}.xml', 'host_fingerprint' => 'SHA256:' . str_repeat('a', 43),
                'username' => 'test-upload', 'private_key_env' => 'FEED_DOCTOR_TEST_KEY_FILE',
            ],
            'object-target' => [
                'enabled' => true, 'type' => 's3', 'profile_id' => 5, 'bucket' => 'private-bucket',
                'key' => 'private/publish.xml', 'region' => 'eu-west-1',
            ],
            'disabled' => ['enabled' => false],
        ]);
        $command = new CommandTester(new DoctorCommand($doctor));
        self::assertSame(1, $command->execute([]));
        $output = $command->getDisplay();
        $result = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
        $connections = $result['remote']['connections'];
        self::assertSame(['google', 'meta', 'https', 'sftp', 's3'], array_column($connections, 'type'));
        self::assertSame('configured', $connections[0]['status']);
        self::assertSame(['status' => 'not_requested'], $connections[0]['live']);
        self::assertSame('needs_attention', $connections[3]['status']);
        self::assertSame('aws_credential_chain', $connections[4]['authentication']);
        self::assertSame('configured', $result['title_ranking']['status']);
        foreach ([
            'test-remote-token', 'test-merchant-token', 'FEED_DOCTOR_TEST_TOKEN', 'example.test',
            'private-destination', '/private/', 'private-bucket', 'private-key-file', 'google-target',
            '26382211', '99139299', '28378233',
        ] as $detail) {
            self::assertStringNotContainsString($detail, $output);
        }
        self::assertSame([], $this->requests);
    }

    public function testExplicitGoogleCheckUsesOAuthThenReadsTheSelectedApiSource(): void
    {
        $connections = $this->connections();
        unset($connections['google-target']['token_env']);
        $connections['google-target'] += [
            'client_id_env' => 'FEED_DOCTOR_TEST_CLIENT_ID',
            'client_secret_env' => 'FEED_DOCTOR_TEST_CLIENT_SECRET',
            'refresh_token_env' => 'FEED_DOCTOR_TEST_REFRESH_TOKEN',
        ];
        $source = 'accounts/26382211/dataSources/99139299';
        $doctor = $this->doctor(
            $connections,
            $this->response(['access_token' => 'test-oauth-token']),
            $this->response([
                'name' => $source, 'input' => 'API',
                'primaryProductDataSource' => ['contentLanguage' => 'en', 'feedLabel' => 'US'],
            ])
        );
        $result = $doctor->run('google-target', true, false);
        self::assertSame('ok', $result['status']);
        self::assertSame(['status' => 'verified'], $result['remote']['connections'][0]['live']);
        self::assertCount(2, $this->requests);
        $oauth = $this->requests[0]['request'];
        $catalog = $this->requests[1]['request'];
        self::assertSame('POST', $oauth->getMethod());
        self::assertSame('https://oauth2.googleapis.com/token', (string)$oauth->getUri());
        self::assertSame('GET', $catalog->getMethod());
        self::assertSame('https://merchantapi.googleapis.com/datasources/v1/' . $source, (string)$catalog->getUri());
        self::assertSame('Bearer test-oauth-token', $catalog->getHeaderLine('Authorization'));
        self::assertSame('', (string)$catalog->getBody());
        self::assertFalse($this->requests[1]['options']['allow_redirects']);
    }

    public function testGoogleReportsIncompatibleApiSourceWithoutPublishing(): void
    {
        $doctor = $this->doctor($this->connections(), $this->response([
            'name' => 'accounts/26382211/dataSources/99139299', 'input' => 'API',
            'primaryProductDataSource' => ['contentLanguage' => 'de', 'feedLabel' => 'DE'],
        ]));
        $result = $doctor->run('google-target', true, false);
        self::assertSame('needs_attention', $result['status']);
        self::assertSame('incompatible', $result['remote']['connections'][0]['live']['status']);
        self::assertCount(1, $this->requests);
        self::assertSame('GET', $this->requests[0]['request']->getMethod());
    }

    public function testMetaRequestsCatalogMetadataAndMasksProviderErrors(): void
    {
        $doctor = $this->doctor(
            $this->connections(),
            $this->response(['id' => '28378233', 'product_count' => 0]),
            $this->response(['id' => '28378233']),
            $this->response(['error' => ['type' => 'OAuthException', 'code' => 190, 'message' => 'test-private-detail']], 400)
        );
        $result = $doctor->run('meta-target', true, false);
        self::assertSame(['status' => 'verified'], $result['remote']['connections'][0]['live']);
        $result = $doctor->run('meta-target', true, false);
        self::assertSame('failed', $result['remote']['connections'][0]['live']['status']);
        $command = new CommandTester(new DoctorCommand($doctor));
        self::assertSame(1, $command->execute(['--connection' => 'meta-target', '--check-remote' => true]));
        self::assertStringContainsString('configured credentials and their expiry', $command->getDisplay());
        self::assertStringNotContainsString('test-private-detail', $command->getDisplay());
        self::assertStringNotContainsString('meta-target', $command->getDisplay());
        foreach ($this->requests as $request) {
            self::assertSame('GET', $request['request']->getMethod());
            self::assertSame('https://graph.facebook.com/v27.0/28378233?fields=id%2Cproduct_count', (string)$request['request']->getUri());
            self::assertSame('Bearer test-remote-token', $request['request']->getHeaderLine('Authorization'));
            self::assertSame('', (string)$request['request']->getBody());
        }
    }

    public function testMissingCredentialsAndInvalidSelectionBlockLiveRequests(): void
    {
        putenv('FEED_DOCTOR_TEST_TOKEN');
        $doctor = $this->doctor($this->connections());
        $result = $doctor->run('meta-target', true, false);
        self::assertSame('needs_attention', $result['remote']['connections'][0]['status']);
        self::assertSame(['status' => 'blocked'], $result['remote']['connections'][0]['live']);
        $result = $doctor->run(null, true, true);
        self::assertSame([], $result['remote']['connections']);
        self::assertSame('blocked', $result['title_ranking']['live']['status']);
        self::assertSame([], $this->requests);
    }

    public function testOpenAiOnlyRunsOnOptInWithOneFixedSyntheticItem(): void
    {
        putenv('KRAMKIT_FEED_AI_PROVIDER=openai');
        $doctor = $this->doctor([], $this->response([
            'status' => 'completed',
            'output' => [[
                'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                'content' => [['type' => 'output_text', 'text' => '{"orders":[["title","color"]]}']],
            ]],
        ]));
        $result = $doctor->run(null, false, false);
        self::assertSame(['status' => 'not_requested'], $result['title_ranking']['live']);
        self::assertSame([], $this->requests);

        $command = new CommandTester(new DoctorCommand($doctor));
        self::assertSame(0, $command->execute(['--probe-openai' => true]));
        self::assertSame(['status' => 'verified'], json_decode($command->getDisplay(), true)['title_ranking']['live']);
        self::assertStringNotContainsString('test-openai-key', $command->getDisplay());
        self::assertStringNotContainsString('test-model', $command->getDisplay());
        self::assertCount(1, $this->requests);
        $request = $this->requests[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.openai.com/v1/responses', (string)$request->getUri());
        $body = json_decode((string)$request->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertFalse($body['store']);
        self::assertSame(
            ['items' => [['title' => 'Sample cotton T-shirt', 'color' => 'Blue']]],
            json_decode($body['input'], true, 8, JSON_THROW_ON_ERROR)
        );
    }

    private function doctor(array $connections, Response ...$responses): Doctor
    {
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->method('get')->with('kramkit_feed_remote', [])->willReturn($connections);
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        $client = new Client(['handler' => $stack]);
        $http = new Http($client);
        return new Doctor(
            new Connection($deployment),
            new Readiness(),
            new CatalogProbe($http, new GoogleAuth($http)),
            new AiTitles($client)
        );
    }

    private function connections(): array
    {
        return [
            'google-target' => [
                'enabled' => true, 'type' => 'google', 'profile_id' => 1, 'account' => '26382211', 'source' => '99139299',
                'language' => 'en', 'label' => 'US', 'token_env' => 'FEED_DOCTOR_TEST_TOKEN',
            ],
            'meta-target' => [
                'enabled' => true, 'type' => 'meta', 'profile_id' => 2, 'catalog' => '28378233',
                'token_env' => 'FEED_DOCTOR_TEST_TOKEN',
            ],
        ];
    }

    private function response(array $json, int $status = 200): Response
    {
        return new Response($status, [], json_encode($json, JSON_THROW_ON_ERROR));
    }
}
