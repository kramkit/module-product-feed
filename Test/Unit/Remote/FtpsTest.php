<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Remote;

use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Ftps;
use PHPUnit\Framework\TestCase;

final class FtpsTest extends TestCase
{
    private const PASSWORD_ENV = 'KRAMKIT_TEST_FTPS_PASSWORD';

    public function testConnectionAndReadinessExposeNoPassword(): void
    {
        $deployment = $this->createMock(\Magento\Framework\App\DeploymentConfig::class);
        $deployment->method('get')->with('kramkit_feed_remote', [])->willReturn(['partner' => $this->settings()]);
        $settings = (new \KramKit\ProductFeed\Model\Remote\Connection($deployment))->all()['partner'];
        $readiness = new \KramKit\ProductFeed\Model\Diagnostics\Readiness();
        $report = $readiness->connection($settings);
        self::assertSame('configured', $report['status']);
        self::assertSame('ftps_password', $report['authentication']);
        self::assertStringNotContainsString('offline-secret', json_encode([$settings, $report], JSON_THROW_ON_ERROR));
        putenv(self::PASSWORD_ENV);
        self::assertSame('needs_attention', $readiness->connection($settings)['status']);
    }

    public function testDestinationNormalizesOnlyTheNonSecretIdentity(): void
    {
        self::assertSame([
            'host' => 'feed.example.test', 'port' => 21, 'path' => '/incoming/feed-{run}.{ext}',
        ], Ftps::destination($this->settings()));
        self::assertSame('2001:db8::1', Ftps::destination([
            'host' => '2001:0DB8:0:0:0:0:0:1', 'port' => '2121',
        ] + $this->settings())['host']);
    }

    public function testRejectsInlineSecretsAndUnsafePathsBeforeConnecting(): void
    {
        foreach ([
            ['host' => 'ftp://feed.example.test'],
            ['host' => 'user:password@feed.example.test'],
            ['port' => 65536],
            ['port' => true],
            ['path' => '/incoming/../feed-{run}.{ext}'],
            ['path' => '/incoming/feed-{run}.{ext}%0d%0a'],
            ['path' => "/incoming/feed-{run}\r\nDELE other"],
            ['path' => '/incoming/{run}/feed.{ext}'],
            ['path' => '/incoming/feed.{ext}'],
            ['path' => '/incoming/feed-{run}.{unknown}'],
            ['path' => '/incoming/feed-{run}.{run}'],
            ['password' => 'local-password'],
            ['secret' => 'local-password'],
            ['password_env' => 'local-password'],
            ['username' => "feed-user\nPASS"],
        ] as $change) {
            try {
                Ftps::destination($change + $this->settings());
                self::fail('Expected invalid FTPS settings.');
            } catch (Failure $failure) {
                self::assertSame('invalid_ftps_destination', $failure->reason);
                self::assertTrue($failure->connectionWide);
                self::assertFalse($failure->retryable);
            }
        }
    }

    public function testEveryRequestRequiresTlsAndFinalNameFollowsAValidSizeProbe(): void
    {
        $stream = fopen('php://memory', 'w+b');
        $bytes = "A\0B\xff\r\n";
        fwrite($stream, $bytes);
        rewind($stream);
        $transfer = $this->getMockBuilder(Ftps::class)->onlyMethods(['transfer'])->getMock();
        $requests = [];
        $transfer->expects(self::exactly(3))->method('transfer')->willReturnCallback(
            static function (\CurlHandle $curl, array $options) use (&$requests, $bytes): int {
                $requests[] = $options;
                return count($requests) === 2 ? strlen($bytes) : -1;
            }
        );
        try {
            $transfer->send($this->settings() + ['name' => 'managed', 'fingerprint' => 'test', '_profile_locked' => true],
                $stream, 39, 'csv');
            [$upload, $probe, $rename] = $requests;
            self::assertSame($stream, $upload[CURLOPT_INFILE]);
            self::assertSame(strlen($bytes), $upload[CURLOPT_INFILESIZE]);
            self::assertTrue($upload[CURLOPT_UPLOAD]);
            self::assertSame($upload[CURLOPT_URL], $probe[CURLOPT_URL]);
            self::assertTrue($probe[CURLOPT_NOBODY]);
            self::assertMatchesRegularExpression(
                '#\Aftp://feed\.example\.test:21//incoming/\.feed-[a-f0-9]{24}\.part\z#',
                $upload[CURLOPT_URL]
            );
            $temporary = substr((string)parse_url($upload[CURLOPT_URL], PHP_URL_PATH), 1);
            self::assertSame(['RNFR ' . $temporary, 'RNTO /incoming/feed-39.csv'], $rename[CURLOPT_QUOTE]);

            foreach ($requests as $request) {
                self::assertSame(CURLUSESSL_ALL, $request[CURLOPT_USE_SSL]);
                self::assertSame(CURLFTPAUTH_TLS, $request[CURLOPT_FTPSSLAUTH]);
                self::assertSame(CURL_SSLVERSION_TLSv1_2, $request[CURLOPT_SSLVERSION]);
                self::assertTrue($request[CURLOPT_SSL_VERIFYPEER]);
                self::assertSame(2, $request[CURLOPT_SSL_VERIFYHOST]);
                self::assertFalse($request[CURLOPT_FOLLOWLOCATION]);
                self::assertTrue($request[CURLOPT_FTP_SKIP_PASV_IP]);
                self::assertFalse($request[CURLOPT_TRANSFERTEXT]);
                self::assertSame('', $request[CURLOPT_PROXY]);
                self::assertSame('offline-secret', $request[CURLOPT_PASSWORD]);
                self::assertStringNotContainsString('offline-secret', $request[CURLOPT_URL]);
            }
        } finally {
            fclose($stream);
        }
    }

    public function testSizeMismatchDeletesTheTemporaryFileWithoutRenaming(): void
    {
        $transfer = $this->getMockBuilder(Ftps::class)->onlyMethods(['transfer'])->getMock();
        $requests = [];
        $transfer->expects(self::exactly(3))->method('transfer')->willReturnCallback(
            static function (\CurlHandle $curl, array $options) use (&$requests): int {
                $requests[] = $options;
                return 2;
            }
        );
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'abc');
        rewind($stream);
        try {
            $transfer->send($this->settings(), $stream, 1, 'csv');
            self::fail('Expected remote size mismatch.');
        } catch (Failure $failure) {
            self::assertSame('ftps_size_mismatch', $failure->reason);
            $temporary = substr((string)parse_url($requests[0][CURLOPT_URL], PHP_URL_PATH), 1);
            self::assertSame(['DELE ' . $temporary], $requests[2][CURLOPT_QUOTE]);
        } finally {
            fclose($stream);
        }
    }

    public function testRejectsNonRewoundStreamBeforeTransport(): void
    {
        $transfer = $this->getMockBuilder(Ftps::class)->onlyMethods(['transfer'])->getMock();
        $transfer->expects(self::never())->method('transfer');
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'abc');
        try {
            $this->expectExceptionMessage('invalid_ftps_file');
            $transfer->send($this->settings(), $stream, 1, 'csv');
        } finally {
            fclose($stream);
        }
    }

    protected function setUp(): void
    {
        putenv(self::PASSWORD_ENV . '=offline-secret');
    }

    protected function tearDown(): void
    {
        putenv(self::PASSWORD_ENV);
    }

    private function settings(): array
    {
        return [
            'type' => 'ftps',
            'enabled' => true,
            'automatic' => false,
            'profile_id' => 4,
            'host' => 'FEED.EXAMPLE.TEST.',
            'path' => '/incoming/feed-{run}.{ext}',
            'username' => 'feed-user',
            'password_env' => self::PASSWORD_ENV,
        ];
    }
}
