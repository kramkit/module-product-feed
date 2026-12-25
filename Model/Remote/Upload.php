<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

class Upload
{
    public function __construct(private readonly Http $http)
    {
    }

    public function send(array $connection, $stream, int $run, string $format): void
    {
        $type = match ($format) {
            'xml' => 'application/xml',
            'tsv' => 'text/tab-separated-values',
            'json' => 'application/json',
            'jsonl' => 'application/x-ndjson',
            default => 'text/csv',
        };
        try {
            match ($connection['type']) {
                'https' => $this->http->request(
                    'PUT',
                    $this->expand($connection['url'], $run, $format),
                    isset($connection['token_env']) ? Connection::secret($connection, 'token_env') : null,
                    ['headers' => ['Content-Type' => $type], 'body' => $stream, 'timeout' => 30]
                ),
                's3' => $this->s3($connection, $stream, $run, $format, $type),
                'ftps' => (new Ftps())->send($connection, $stream, $run, $format),
                'sftp' => $this->sftp($connection, $stream, $run, $format),
            };
        } catch (Failure $failure) {
            throw new Failure($failure->reason, $failure->retryable, true, $failure->retryAfter, $failure->httpStatus);
        } catch (AwsException $exception) {
            $status = $exception->getStatusCode();
            $retry = $status === null || $status === 429 || $status >= 500;
            throw new Failure('s3_' . ($status ?? 'transport_unavailable'), $retry, true);
        } catch (\Throwable) {
            throw new Failure($connection['type'] . '_transfer_unavailable', true, true);
        }
    }

    private function s3(array $connection, $stream, int $run, string $format, string $type): void
    {
        if (!class_exists(S3Client::class)) {
            throw new Failure('s3_library_unavailable', false, true);
        }
        $s3 = new S3Client([
            'version' => 'latest', 'region' => $connection['region'], 'scheme' => 'https',
            'ignore_configured_endpoint_urls' => true, 'retries' => 0,
            'http' => ['verify' => true, 'allow_redirects' => false, 'connect_timeout' => 4, 'timeout' => 30],
        ]);
        $s3->putObject([
            'Bucket' => $connection['bucket'],
            'Key' => $this->expand($connection['key'], $run, $format),
            'Body' => $stream,
            'ContentType' => $type,
            'ServerSideEncryption' => 'AES256',
        ]);
    }

    private function sftp(array $connection, $stream, int $run, string $format): void
    {
        if (!class_exists(SFTP::class)) {
            throw new Failure('sftp_library_unavailable', false, true);
        }
        $file = Connection::secret($connection, 'private_key_env');
        if (!str_starts_with($file, '/') || !is_file($file) || !is_readable($file) || filesize($file) > 65536
            || (fileperms($file) & 0077) !== 0
        ) {
            throw new Failure('invalid_sftp_key_file', false, true);
        }
        $ssh = new SFTP($connection['host'], $connection['port'], 10);
        $serverKey = $ssh->getServerPublicHostKey();
        if (!is_string($serverKey) || !hash_equals($connection['host_fingerprint'], self::fingerprint($serverKey))) {
            throw new Failure('sftp_host_key_mismatch', false, true);
        }
        try {
            $secret = isset($connection['passphrase_env']) ? Connection::secret($connection, 'passphrase_env') : false;
            $key = PublicKeyLoader::loadPrivateKey((string)file_get_contents($file), $secret);
        } catch (Failure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new Failure('invalid_sftp_key_file', false, true);
        }
        if (!$ssh->login((string)$connection['username'], $key)) {
            throw new Failure('sftp_authentication_failed', false, true);
        }
        $destination = $this->expand($connection['path'], $run, $format);
        if ($ssh->is_file($destination)) {
            $local = hash_init('sha256');
            hash_update_stream($local, $stream);
            $remote = hash_init('sha256');
            $read = $ssh->get($destination, static function (string $bytes) use ($remote): void {
                hash_update($remote, $bytes);
            });
            if (!$read || !hash_equals(hash_final($local), hash_final($remote))) {
                throw new Failure('sftp_destination_exists', false, true);
            }
            return;
        }
        $temporary = $destination . '.' . bin2hex(random_bytes(8)) . '.part';
        try {
            if (!$ssh->put($temporary, $stream) || !$ssh->rename($temporary, $destination)) {
                throw new Failure('sftp_write_failed', true, true);
            }
        } catch (\Throwable $error) {
            if ($ssh->is_file($temporary) && !$ssh->delete($temporary, false)) {
                throw new Failure('sftp_cleanup_failed', false, true);
            }
            throw $error;
        }
    }

    public static function fingerprint(string $publicKey): string
    {
        $parts = explode(' ', $publicKey, 3);
        $blob = base64_decode($parts[1] ?? '', true);
        return $blob === false || $blob === '' ? '' : 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    private function expand(string $path, int $run, string $format): string
    {
        return strtr($path, ['{run}' => (string)$run, '{ext}' => $format]);
    }
}
