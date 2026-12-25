<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Analysis;
use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Offer;
use KramKit\ProductFeed\Model\Publication\Buffer;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php')) {
    exit("Run from a disposable Magento root.\n");
}
require_once 'app/bootstrap.php';
$count = (int)($argv[1] ?? 350000);
if ($count < 2000 || $count > 1000000) {
    exit("Choose 2,000 to 1,000,000 synthetic products.\n");
}
$dir = sys_get_temp_dir() . '/' . bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create a test directory.');
}
$cleanup = static function () use ($dir): void {
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
};
register_shutdown_function($cleanup);
$start = hrtime(true);
try {
    $source = static function (int $after) use ($count): Generator {
        for ($id = $after + 1; $id <= $count; ++$id) {
            yield [
                'entity_id' => $id, 'sku' => 'TEST-' . $id, 'type' => 'simple', 'visible' => false,
                'attributes' => ['name' => 'Cotton shirt', 'description' => 'Soft cotton', 'size' => 'S'],
                'price' => '12.00 EUR', 'sale_price' => '10.00 EUR', 'link' => 'https://example.org/shirt#v=' . $id,
                'image_link' => 'https://example.org/blue.jpeg', 'salable' => true, 'category_ids' => [2],
                'parent_sku' => 'GROUP-' . intdiv($id, 10), 'parent_attributes' => [], 'parent_image_link' => '',
                'parent_category_ids' => [], 'variant_options' => ['size' => 'S'], 'child_count' => 0, 'issues' => [],
            ];
        }
    };
    $buffer = new Buffer($dir . '/data.db');
    try {
        $buffer->extract(static function (int $after) use ($source): Generator {
            foreach ($source($after) as $row) {
                if ($row['entity_id'] === 1234) {
                    throw new RuntimeException('Simulated interruption');
                }
                yield $row;
            }
        });
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Simulated interruption') {
            throw $error;
        }
    }
    unset($buffer);
    $buffer = new Buffer($dir . '/data.db');
    $resume = $buffer->cursor();
    if ($resume !== 1000) {
        throw new RuntimeException('Unexpected durable cursor.');
    }
    $buffer->extract($source);
    $extracted = hrtime(true);
    $definition = new Definition();
    $d = $definition->defaults(1, ['size' => 'Size']);
    $d['mapping']['brand'] = '=Sample';
    $d['channel'] = 'meta';
    $writer = new Writer();
    $feed = fopen($dir . '/feed.xml', 'xb');
    $offers = fopen($dir . '/offers.jsonl', 'xb');
    $writer->open($feed, 'meta', 'xml', 'Synthetic catalog', 'https://example.org/');
    $analysis = new Analysis(new Offer(), new Auditor(), $definition);
    $summary = $analysis->inspect($buffer->rows(), $d, static function (array $item) use ($writer, $offers): void {
        if ($item['status'] !== 'eligible') {
            throw new RuntimeException(json_encode($item['issues'], JSON_THROW_ON_ERROR));
        }
        $snapshot = $writer->write($item['audited'] ?? $item['row']);
        $line = json_encode($snapshot, JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($offers, $line) !== strlen($line)) {
            throw new RuntimeException('Cannot write offers.');
        }
    }, buffer: $buffer);
    $writer->close();
    fclose($feed);
    fclose($offers);
    $written = hrtime(true);
    (new Verifier())->verify($dir . '/feed.xml', 'meta', 'xml', $count);
    $finished = hrtime(true);
    echo json_encode([
        'case' => 'synthetic_' . $count, 'ms' => round(($finished - $start) / 1e6, 3),
        'extraction_ms' => round(($extracted - $start) / 1e6, 3),
        'generation_ms' => round(($written - $extracted) / 1e6, 3),
        'verification_ms' => round(($finished - $written) / 1e6, 3),
        'feed' => hash_file('sha256', $dir . '/feed.xml'),
        'snapshot' => hash_file('sha256', $dir . '/offers.jsonl'),
        'accepted' => $summary['counts']['eligible'], 'resume_after' => $resume,
        'seconds' => round(($finished - $start) / 1e9, 2),
        'php_peak_bytes' => memory_get_peak_usage(true), 'xml_bytes' => filesize($dir . '/feed.xml'),
        'snapshot_bytes' => filesize($dir . '/offers.jsonl'), 'checkpoint_bytes' => filesize($dir . '/data.db'),
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    unset($buffer);
    $cleanup();
    if (is_dir($dir)) {
        throw new RuntimeException('Temporary files remain.');
    }
}
