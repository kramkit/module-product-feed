<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Enrichment\CopyApi;
use KramKit\ProductFeed\Model\Enrichment\CopyFacts;
use KramKit\ProductFeed\Model\Enrichment\Suggestions;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Optimization\Approval;
use KramKit\ProductFeed\Model\Optimization\Recommendations;
use KramKit\ProductFeed\Model\Optimization\Snapshot;
use KramKit\ProductFeed\Model\Optimization\StaleSnapshot;
use Magento\Framework\App\Filesystem\DirectoryList;

$magento = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !is_file($magento . '/app/bootstrap.php')) {
    exit("Supply a Magento installation root for framework autoloading.\n");
}
require $magento . '/app/bootstrap.php';
$source = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($source): void {
    $prefix = 'KramKit\\ProductFeed\\';
    if (str_starts_with($class, $prefix)) {
        $path = $source . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
}, true, true);

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$root = sys_get_temp_dir() . '/feed-test-' . bin2hex(random_bytes(12));
$artifacts = new Artifacts(new DirectoryList($root));
$file = null;
try {
    $file = $artifacts->create(1, 'offers.jsonl');
    $first = ['id' => 'L-001', 'title' => 'Lampe', 'brand' => 'Atelier', 'description' => 'Éclairage doux. Éclairage doux.'];
    $second = ['id' => 'l-001', 'title' => 'Case-sensitive SKU', 'brand' => 'Other'];
    $large = ['id' => 'L-002', 'title' => 'Large row', 'link' => str_repeat('a', 1100000)];
    foreach ([$first, $large, $second] as $fixture) {
        fwrite($file, json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
    fclose($file);
    $file = null;
    $path = $artifacts->path(1, 'offers.jsonl');
    $snapshot = new Snapshot($artifacts);
    $job = ['run_id' => 1, 'cursor' => 0, 'checkpoint' => $snapshot->seal(1, hash_file('sha256', $path))];
    $page = $snapshot->page($job, 2);
    $check(array_column($page['rows'], 'id') === ['L-001', 'L-002'], 'Snapshot paging failed.');
    $check(!isset($page['rows'][1]['link']), 'Worker retained a field outside the facts allowlist.');
    $job['cursor'] = $page['cursor'];
    $next = $snapshot->page($job, 2);
    $check(array_column($next['rows'], 'id') === ['l-001'] && $next['cursor'] === filesize($path), 'Snapshot resume failed.');

    $api = new class () extends CopyApi {
        public function __construct()
        {
        }

        public function select(array $facts): array
        {
            throw new RuntimeException('Local optimization called the external provider.');
        }
    };
    $optimizer = new Recommendations(new CopyFacts(new Suggestions()), $api);
    $approved = $optimizer->draft([$page['rows'][0]], 'google', Recommendations::TITLE);
    $definition = ['channel' => 'google', 'supplement_mode' => 'fill', 'supplement_format' => 'tsv',
        'supplement_data' => "sku\ttitle\tcolor\nL-001\tOriginal supplement\tBleu\nother\tCatalog fallback\t"];
    $saved = (new Approval())->merge($definition, $approved);
    $check(array_intersect_key($saved, $definition) === $definition, 'Approval rewrote the merchant supplement.');
    $inputs = new Supplement($saved);
    $offer = $inputs->apply($first);
    $check($offer['title'] === 'Lampe – Atelier' && $offer['color'] === 'Bleu', 'The approved overlay did not apply.');
    $check($inputs->apply($second) === $second, 'A case-sensitive SKU matched incorrectly.');
    $check($inputs->apply(['id' => 'other', 'title' => 'Catalog title'])['title'] === 'Catalog title', 'Existing fill behavior changed.');
    $description = $optimizer->draft([$page['rows'][0]], 'google', Recommendations::DESCRIPTION);
    $updated = new Supplement((new Approval())->merge($saved, $description));
    $result = $updated->apply($first);
    $check($result['description'] === 'Éclairage doux.' && $result['title'] === 'Lampe – Atelier', 'Approval dropped an earlier copy field.');

    $file = fopen($path, 'r+b');
    fseek($file, $job['cursor'] + 7);
    fwrite($file, 'Z');
    fclose($file);
    $file = null;
    try {
        $snapshot->page($job, 2);
        throw new RuntimeException('A same-size snapshot change was accepted.');
    } catch (StaleSnapshot) {
        $check(true, 'Snapshot rejected a same-size change.');
    }
    echo "Passed offline snapshot paging, authentication, local recommendations and exact-SKU approval checks.\n";
} finally {
    if (is_resource($file)) {
        fclose($file);
    }
    $artifacts->remove(1);
    foreach (['/var/kramkit_product_feed', '/var', ''] as $directory) {
        if (is_dir($root . $directory)) {
            rmdir($root . $directory);
        }
    }
}
