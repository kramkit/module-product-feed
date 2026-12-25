<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Publication;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Priorities;
use KramKit\ProductFeed\Model\Publication\Buffer;
use KramKit\ProductFeed\Model\Publication\Comparison;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class ProtectionTest extends TestCase
{
    private string $root;
    private Artifacts $files;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/' . bin2hex(random_bytes(12));
        $this->files = new Artifacts(new DirectoryList($this->root));
    }

    protected function tearDown(): void
    {
        foreach ([1, 2] as $id) {
            $this->files->remove($id);
        }
        foreach (['/var/kramkit_product_feed', '/var', ''] as $suffix) {
            if (is_dir($this->root . $suffix)) {
                rmdir($this->root . $suffix);
            }
        }
    }

    public function testCompareEffectivePriceCurrencyStockAndIdentity(): void
    {
        $rows = [
            ['id' => 'A', 'price' => '120 EUR', 'sale_price' => '100 EUR', 'availability' => 'in_stock'],
            ['id' => 'B', 'price' => '90 EUR', 'availability' => 'in_stock'],
            ['id' => 'C', 'price' => '12 EUR', 'availability' => 'in_stock'],
        ];
        $stream = $this->files->create(1, 'offers.jsonl');
        foreach ($rows as $row) {
            fwrite($stream, json_encode($row) . "\n");
        }
        fclose($stream);
        $published = ['id' => 1, 'summary' => [
            'counts' => ['eligible' => 3], 'offers_hash' => hash_file('sha256', $this->files->path(1, 'offers.jsonl')),
        ]];
        $d = (new Definition())->defaults(1, []);
        $out = $this->files->create(2, 'changes.csv');
        $db = (new Buffer($this->files->path(2, 'buffer.db')))->database();
        $guard = new Comparison($db, $this->files, $out, $d, $published);
        $rows[0]['sale_price'] = '130 EUR';
        $rows[0]['price'] = '140 EUR';
        $rows[0]['availability'] = 'out_of_stock';
        $rows[1]['price'] = '90 USD';
        $rows[2]['id'] = 'D';
        foreach ($rows as $row) {
            $guard->observe($row, json_encode($row) . "\n");
        }
        $result = $guard->finish(['counts' => ['eligible' => 3, 'errors' => 1], 'reason' => ''], true);
        fclose($out);
        $diff = $result['comparison'];
        self::assertSame(2, $diff['compared']);
        self::assertSame(2, $diff['price']);
        foreach (['large_price', 'currency', 'stock', 'removed', 'added'] as $key) {
            self::assertSame(1, $diff[$key], $key);
        }
        foreach (['Strict', 'currency', 'removed', 'large_price', 'stock'] as $word) {
            self::assertStringContainsString($word, $result['reason']);
        }
        self::assertStringContainsString('"C","removed"', file_get_contents($this->files->path(2, 'changes.csv')));
    }

    public function testResumeUsesOnlyDurableBatchesAndSealsRead(): void
    {
        $this->files->create(1, 'report.csv');
        $file = $this->files->path(1, 'buffer.db');
        $buffer = new Buffer($file);
        try {
            $buffer->extract(static function (): \Generator {
                for ($id = 1; $id <= 1100; ++$id) {
                    yield ['entity_id' => $id];
                }
                throw new \RuntimeException('test');
            });
            self::fail('The reader stopped early.');
        } catch (\RuntimeException $e) {
            self::assertSame('test', $e->getMessage());
        }
        unset($buffer);
        $buffer = new Buffer($file);
        $buffer->extract(static function (int $after): \Generator {
            self::assertSame(1000, $after);
            yield ['entity_id' => 1001];
        });
        $buffer->extract(static fn() => self::fail('Sealed buffer was read twice.'));
        self::assertSame(1001, iterator_count($buffer->rows()));
        self::assertSame(0600, fileperms($file) & 0777);
    }

    public function testSalesAndClickPriorityNeverPromotesWarningsAboveErrors(): void
    {
        $stream = fopen('php://memory', 'w+b');
        $this->files->csv($stream, ['product_id', 'sku', 'status', 'severity', 'code', 'field', 'message']);
        foreach ([['B', 'warning'], ['C', 'error'], ['A', 'error'], ['=D', 'error'], ['E', 'info']] as $i => [$sku, $level]) {
            $this->files->csv($stream, [$i + 1, $sku, '', $level, 'missing', 'stock', 'Review stock.']);
        }
        rewind($stream);
        $out = Priorities::rank($stream, [['sku' => 'B', 'revenue' => 500], ['sku' => '=D', 'revenue' => 10]],
            [['sku' => 'A', 'clicks' => 7], ['sku' => 'A', 'clicks' => 2]]);
        fclose($stream);
        self::assertSame(['=D', 'A', 'C', 'B'], array_column($out, 'sku'));
        self::assertSame(9, $out[1]['clicks']);
    }

    public function testLegacyCountGuardAndStrictModeAreIndependentOfCoverage(): void
    {
        $d = (new Definition())->defaults(1, []);
        $out = $this->files->create(1, 'changes.csv');
        $db = (new Buffer($this->files->path(1, 'buffer.db')))->database();
        $guard = new Comparison($db, $this->files, $out, $d, ['summary' => ['counts' => ['eligible' => 100]]]);
        $result = $guard->finish(['reason' => '', 'counts' => ['eligible' => 1, 'errors' => 0]], false);
        fclose($out);
        self::assertFalse($result['comparison']['exact']);
        self::assertSame(99, $result['comparison']['removed']);
        self::assertNotSame('', $result['reason']);
    }

    public function testInvalidScheduleAndLocalInventoryAreRejected(): void
    {
        $definition = new Definition();
        $attributes = ['name' => '', 'description' => '', 'short_description' => ''];
        foreach ([['interval' => 1, 'interval_minutes' => 5], ['max_removed' => 101], ['channel' => 'google_local_inventory']] as $d) {
            try {
                $definition->validate($d + ['name' => 'Test','store_id' => 1], [1 => 'Store'], $attributes);
                self::fail('Unexpected valid profile.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }
}
