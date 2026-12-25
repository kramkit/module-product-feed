<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Export;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Export\Parquet;
use KramKit\ProductFeed\Model\Export\ParquetWriter;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;

final class ParquetTest extends TestCase
{
    private const PROFILE = ['id' => 2, 'published_id' => 4, 'revision' => 3,
        'definition' => ['channel' => 'google', 'format' => 'csv']];

    public function testExportsOnlyTheReadyCurrentPublicationWhileHoldingTheProfileLock(): void
    {
        $profiles = $this->createMock(Profiles::class);
        $artifacts = $this->createMock(Artifacts::class);
        $pilot = $this->createMock(Pilot::class);
        $writer = $this->createMock(ParquetWriter::class);
        $insideLock = false;
        $profiles->expects(self::once())->method('locked')->with(2, self::callback('is_callable'))
            ->willReturnCallback(static function (int $id, callable $action) use (&$insideLock) {
                $insideLock = true;
                try {
                    return $action(self::PROFILE);
                } finally {
                    $insideLock = false;
                }
            });
        $pilot->expects(self::once())->method('run')->with(2)->willReturnCallback(static function () use (&$insideLock): array {
            self::assertTrue($insideLock);
            return ['status' => 'ready', 'checks' => ['snapshot_rows' => 7]];
        });
        $hash = str_repeat('a', 64);
        $profiles->expects(self::once())->method('run')->with(4)->willReturn([
            'id' => 4, 'profile_id' => 2, 'revision' => 3, 'status' => 'published',
            'summary' => ['counts' => ['eligible' => 7], 'offers_hash' => $hash],
        ]);
        $artifacts->expects(self::once())->method('path')->with(4, 'offers.jsonl')->willReturn('/private/4-offers.jsonl');
        $writer->expects(self::once())->method('write')->with('/private/4-offers.jsonl', '2-4.parquet',
            array_keys(Layout::resolve('google', 'csv', '')['fields']), 2, 4, 7, $hash
        )->willReturnCallback(static function () use (&$insideLock): array {
            self::assertTrue($insideLock);
            return ['status' => 'exported'];
        });
        self::assertSame(['status' => 'exported'], (new Parquet($profiles, $artifacts, $pilot, $writer))->export(2));
        self::assertFalse($insideLock);
    }

    public function testUnapprovedOrInvalidlyNamedExportNeverCallsTheWriter(): void
    {
        $profiles = $this->createMock(Profiles::class);
        $artifacts = $this->createStub(Artifacts::class);
        $pilot = $this->createMock(Pilot::class);
        $writer = $this->createMock(ParquetWriter::class);
        $writer->expects(self::never())->method('write');
        $profiles->expects(self::once())->method('locked')->willReturnCallback(static fn(int $id, callable $action) => $action(self::PROFILE));
        $pilot->expects(self::once())->method('run')->willReturn([
            'status' => 'blocked', 'blockers' => [['code' => 'publication_unapproved']],
        ]);
        $export = new Parquet($profiles, $artifacts, $pilot, $writer);
        $this->failsWith('invalid_parquet_name', static fn() => $export->export(2, '../escape.parquet'));
        $this->failsWith('publication_unapproved', static fn() => $export->export(2));
    }

    public function testRequiresExplicitOptionalRuntime(): void
    {
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->expects(self::once())->method('get')->with('kramkit_feed_parquet_python')->willReturn(null);
        $writer = new ParquetWriter($deployment);
        $this->failsWith('parquet_runtime_unavailable', static fn() => $writer->write('/unavailable', 'x.parquet',
            ['id'], 2, 4, 7, str_repeat('a', 64)));
    }

    public function testRealParquetRoundTripAndAtomicFailure(): void
    {
        $python = getenv('KRAMKIT_TEST_PARQUET_PYTHON');
        if (!is_string($python) || $python === '') {
            self::markTestSkipped('Set KRAMKIT_TEST_PARQUET_PYTHON to a Python interpreter with PyArrow.');
        }
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->method('get')->with('kramkit_feed_parquet_python')->willReturn($python);
        $directory = sys_get_temp_dir() . '/feed-parquet-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $source = $directory . '/offers.jsonl';
        $output = $directory . '/exports/roundtrip.parquet';
        try {
            $rows = '';
            for ($i = 0; $i < 2050; $i++) {
                $row = ['id' => sprintf('%05d', $i), 'title' => "Café \n箱", 'price' => '12.30 EUR', '_entity_id' => '99'];
                if ($i > 0) {
                    $row['brand'] = '';
                }
                $rows .= json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
            }
            self::assertSame(strlen($rows), file_put_contents($source, $rows));
            $hash = hash('sha256', $rows);
            $writer = new ParquetWriter($deployment);
            $fields = ['id', 'title', 'price', 'brand'];
            $result = $writer->write($source, 'roundtrip.parquet', $fields, 2, 4, 2050, $hash);
            self::assertSame(['status' => 'exported', 'profile_id' => 2, 'run_id' => 4, 'file' => $output,
                'rows' => 2050, 'row_groups' => 2, 'offers_sha256' => $hash], $result);
            self::assertSame(0600, fileperms($output) & 0777);
            $script = <<<'PY'
import json, sys
import pyarrow.parquet as pq
parquet = pq.ParquetFile(sys.argv[1])
rows = pq.read_table(sys.argv[1]).to_pylist()
print(json.dumps([parquet.schema_arrow.names, rows[0], rows[-1], parquet.schema_arrow.metadata[b'kramkit.publication_id'].decode()]))
PY;
            $process = proc_open([$python, '-I', '-B', '-c', $script, $output], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $read = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process));
            self::assertSame([
                $fields,
                ['id' => '00000', 'title' => "Café \n箱", 'price' => '12.30 EUR', 'brand' => null],
                ['id' => '02049', 'title' => "Café \n箱", 'price' => '12.30 EUR', 'brand' => ''], '4',
            ], json_decode($read, true, 5, JSON_THROW_ON_ERROR));

            $before = hash_file('sha256', $output);
            $this->failsWith('parquet_file_exists', static fn() => $writer->write($source, 'roundtrip.parquet', $fields, 2, 4, 2050, $hash));
            $this->failsWith('offer_snapshot_integrity_failed', static fn() => $writer->write($source, 'invalid.parquet', $fields, 2, 4, 2050, str_repeat('a', 64)));
            self::assertTrue(symlink($directory . '/absent', dirname($output) . '/link.parquet'));
            $this->failsWith('parquet_file_exists', static fn() => $writer->write($source, 'link.parquet', $fields, 2, 4, 2050, $hash));
            self::assertSame($before, hash_file('sha256', $output));
            self::assertSame(['.', '..', 'link.parquet', 'roundtrip.parquet'], scandir(dirname($output)));
        } finally {
            if (is_dir(dirname($output))) {
                foreach (new \FilesystemIterator(dirname($output)) as $file) {
                    unlink($file->getPathname());
                }
                rmdir(dirname($output));
            }
            if (is_file($source)) {
                unlink($source);
            }
            rmdir($directory);
        }
    }

    private function failsWith(string $reason, callable $callback): void
    {
        try {
            $callback();
            self::fail('The rejected Parquet operation succeeded.');
        } catch (Failure $failure) {
            self::assertSame($reason, $failure->reason);
        }
    }
}
