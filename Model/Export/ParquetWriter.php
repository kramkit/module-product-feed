<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Export;

use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\DeploymentConfig;

class ParquetWriter
{
    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    public function write(string $snapshot, string $name, array $fields, int $profile, int $run, int $count, string $hash): array
    {
        if ($count < 1 || !preg_match('/^[a-f0-9]{64}$/D', $hash) || !in_array('id', $fields, true)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}\.parquet$/D', $name)
        ) {
            throw new Failure('invalid_parquet_input');
        }
        $python = $this->deployment->get('kramkit_feed_parquet_python');
        if (!is_string($python) || !str_starts_with($python, '/') || !is_file($python) || !is_executable($python)
            || !is_callable('proc_open')
        ) {
            throw new Failure('parquet_runtime_unavailable');
        }
        $source = is_file($snapshot) && !is_link($snapshot) ? @fopen($snapshot, 'rb') : false;
        if ($source === false) {
            throw new Failure('offer_snapshot_unavailable');
        }
        $pending = null;
        $temporary = null;
        try {
            $directory = dirname($snapshot) . '/exports';
            if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
                throw new Failure('parquet_private_directory_unavailable');
            }
            $permissions = @fileperms($directory);
            if ($permissions === false || ($permissions & 0077) !== 0 || is_link($directory)) {
                throw new Failure('parquet_private_directory_unavailable');
            }
            $destination = $directory . '/' . $name;
            if (@lstat($destination) !== false) {
                throw new Failure('parquet_file_exists');
            }
            $temporary = $directory . '/.write-' . bin2hex(random_bytes(16));
            $pending = @fopen($temporary, 'x+b');
            if ($pending === false || !chmod($temporary, 0600)) {
                throw new Failure('parquet_private_file_unavailable');
            }
            $result = $this->convert($python, $source, $pending, $fields, $profile, $run, $count, $hash);
            if (!@fsync($pending) || !@link($temporary, $destination)) {
                throw new Failure('parquet_publish_failed');
            }
            return [
                'status' => 'exported', 'profile_id' => $profile, 'run_id' => $run, 'file' => $destination,
                'rows' => $result['rows'], 'row_groups' => $result['row_groups'], 'offers_sha256' => $hash,
            ];
        } finally {
            fclose($source);
            if (is_resource($pending)) {
                fclose($pending);
                unlink($temporary);
            }
        }
    }

    private function convert(string $python, $source, $pending, array $fields, int $profile, int $run, int $count, string $hash): array
    {
        $command = [$python, '-I', '-B', __DIR__ . '/parquet.py', (string)$profile, (string)$run, (string)$count,
            $hash, json_encode($fields, JSON_THROW_ON_ERROR)];
        $descriptors = [0 => $source, 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => $pending];
        $process = @proc_open($command, $descriptors, $pipes, null, ['PATH' => '/usr/bin:/bin']);
        if (!is_resource($process)) {
            throw new Failure('parquet_runtime_unavailable');
        }
        try {
            $response = stream_get_contents($pipes[1], 1024);
        } finally {
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        if ($exit !== 0) {
            throw new Failure(match ($exit) {
                3 => 'parquet_runtime_unavailable',
                4 => 'offer_snapshot_integrity_failed',
                default => 'parquet_conversion_failed',
            });
        }
        $result = is_string($response) ? json_decode($response, true, 4) : null;
        if (($result['rows'] ?? null) !== $count || !is_int($result['row_groups'] ?? null) || $result['row_groups'] < 1
            || fseek($pending, 0) !== 0 || fread($pending, 4) !== 'PAR1'
            || fseek($pending, -4, SEEK_END) !== 0 || fread($pending, 4) !== 'PAR1'
        ) {
            throw new Failure('parquet_verification_failed');
        }
        return $result;
    }
}
