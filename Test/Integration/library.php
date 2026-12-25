<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Library;
use KramKit\ProductFeed\Model\Classification\Workflow;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || !isset($argv[3]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Use a disposable Magento installation. Supply a store ID, an in-stock child SKU and color source.\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$files = $om->get(Artifacts::class);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$sku = $argv[2];
$base = [
    'name' => 'Sample ' . bin2hex(random_bytes(5)), 'store_id' => (int)$argv[1], 'sku_prefix' => $sku,
    'alerts' => 0, 'mapping' => ['color' => $argv[3], 'condition' => '=new', 'gender' => '=unisex',
        'brand' => '=Example', 'age_group' => '=adult', 'gtin' => '', 'product_type' => '=Outerwear > Fleece jackets',
        'google_product_category' => '', 'lead_time' => '=0'],
];
$input = ['name' => ''] + $base;
$comparison = $runner->compareTemplates($input, $sku);
$fits = $comparison['templates'];
$check($comparison['offers'] === 1 && $comparison['scanned'] === 1, 'Expected one offer.');
$check(count($fits) === Library::catalog()['count'], 'Incomplete comparison.');
$check($fits['google_footwear']['passing'] === 1 && $fits['google_footwear']['confirm_condition'], 'Wrong footwear checks.');
$services = Library::destinations();
$check($services['count'] > 130 && $services['count'] === Library::catalog()['direct_destinations'], 'Missing direct destinations.');
foreach ($services['destinations'] as $destination => $service) {
    $key = $service['template'];
    $entry = $service['layouts'][$key];
    $definition = $profiles->validate(['channel' => $key, 'format' => $entry['format']] + $base);
    $check($entry['scope'] === 'channel' && $definition['channel'] === $key && $definition['format'] === $entry['format']
        && isset($fits[$key]), 'Cannot configure and compare ' . $destination);
}
$check(isset($fits['pricemania']['gaps']['shipping_cost']), 'Missing Slovak delivery charge passed.');
$check(isset($fits['compari_ro']['gaps']['price']), 'Wrong Romanian offer currency passed.');
$check($fits['google_grouped']['passing'] === 1, 'Variant options missing.');
$check(isset($fits['google_patch_barcodes']['gaps']['gtin']), 'Missing GTIN passed.');
$check(isset($fits['google_local_inventory']['gaps']['availability']), 'Website stock used for a location.');
$check($fits['google_patch_inventory']['passing'] === 1 && !$fits['google_patch_inventory']['confirm_condition'], 'Fallback applied to absent field.');
$check($runner->compareTemplates($input, 'missing-' . bin2hex(random_bytes(10)))['offers'] === 0, 'Unknown SKU produced a sample.');
$sample = $runner->compareTemplates(['sku_prefix' => ''] + $input);
$check($sample['scanned'] <= 50 && $sample['offers'] <= 12, 'Comparison exceeded sample bounds.');
$parcel = ['channel' => 'google_parcel', 'mapping' => [
    'shipping_length' => '=50 cm', 'shipping_width' => '=20 cm', 'shipping_height' => '=12 cm',
    'shipping_weight' => '=1 kg',
] + $base['mapping']] + $base;
$preview = $runner->preview($parcel, $sku);
$check(str_contains($preview['output'], '<g:shipping_width>20 cm</g:shipping_width>'), 'Missing parcel width.');
$parcel['mapping']['shipping_height'] = '=12 in';
$check(isset($runner->preview($parcel, $sku)['codes']['dimension_set']), 'Mixed parcel units accepted.');
foreach (['google_grouped', 'meta_footwear', 'glami', 'snapchat', 'klaviyo', 'google_patch_copy',
    'kelkoo_direct', 'nabava', 'easyplatform', 'synerise', 'flowbox', 'getresponse'] as $channel) {
    $format = Library::catalog()['templates'][$channel]['format'];
    $preview = $runner->preview(['channel' => $channel, 'format' => $format] + $base, $sku);
    if ($channel === 'klaviyo' && str_starts_with($preview['samples'][0]['row']['image_link'], 'http://')) {
        $check($preview['counts']['rejected'] === 1 && $preview['examples']['invalid_url']['field'] === 'image_link'
            && str_contains($preview['examples']['invalid_url']['message'], 'HTTPS'), 'Unsecured media passed Klaviyo.');
        continue;
    }
    $check($preview['counts']['eligible'] === 1 && str_contains($preview['output'], $sku),
        'No output for ' . $channel . ' ' . json_encode($preview['codes']));
}
$ids = $paths = [];
$dir = sys_get_temp_dir() . '/' . bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create a temporary directory.');
}
try {
    $samplePrice = $runner->preview($base, $sku)['samples'][0]['row']['price'] ?? '';
    if (str_ends_with($samplePrice, ' EUR')) {
        $dutch = ['name' => 'Delivery ' . bin2hex(random_bytes(5)), 'channel' => 'prijsflitser', 'format' => 'xml',
            'condition_confirmed' => 1, 'mapping' => ['shipping_cost' => '=2.35 EUR'] + $base['mapping']] + $base;
        $id = $ids[] = $profiles->save($dutch);
        $published = $runner->execute($id, 'generate', true);
        $check($published['status'] === 'published', 'Dutch shipping catalog failed.');
        $paths[] = $xml = $files->download($published, 'feed');
        $doc = new DOMDocument();
        $check($doc->load($xml, LIBXML_NONET), 'Published delivery file is not XML.');
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('g', \KramKit\ProductFeed\Model\Channel\Layout::GOOGLE_NAMESPACE);
        $check($xpath->evaluate('count(/rss/channel/item/g:shipping[g:country="NL" and g:price="2.35 EUR"])') === 1.0,
            'Published feed is missing its Dutch shipping charge.');
        $dutch['mapping']['shipping_cost'] = '=3.00 USD';
        $profiles->save($dutch, $id, 1);
        $blocked = $runner->execute($id, 'generate', true);
        $check($blocked['status'] === 'blocked' && $files->intact($published)
            && (int)$profiles->get($id)['published_id'] === (int)$published['id'], 'Wrong currency replaced a live file.');
    }
    $definition = ['channel' => 'google_patch_inventory', 'format' => 'tsv'] + $base;
    $id = $ids[] = $profiles->save($definition);
    $run = $runner->execute($id, 'generate', true);
    $check($run['status'] === 'published', 'Supplement was not published. ' . ($run['summary']['reason'] ?? ''));
    $paths[] = $path = $files->download($run, 'feed');
    $data = file($path, FILE_IGNORE_NEW_LINES);
    $check(count($data) === 2 && $data[0] === "id\tprice\tavailability", 'Unexpected inventory columns.');
    $record = str_getcsv($data[1], "\t", '"', '');
    $check($record[0] === $sku && $record[1] !== '' && $record[2] === 'in_stock', 'Invalid inventory values.');
    $definition['mapping']['availability'] = '=unknown';
    $profiles->save($definition, $id, 1);
    $blocked = $runner->execute($id, 'generate', true);
    $check($blocked['status'] === 'blocked' && (int)$profiles->get($id)['published_id'] === (int)$run['id']
        && $files->intact($run), 'An incomplete supplement displaced the approved publication.');
    $id = $ids[] = $profiles->save(['name' => 'Categories ' . bin2hex(random_bytes(5)), 'condition_confirmed' => 1] + $base);
    $published = $runner->execute($id, 'generate', true);
    $check($published['status'] === 'published', 'Category sample failed.');
    file_put_contents($dir . '/sample.txt', "123 - Outerwear > Fleece jackets\n456 - Home > Rugs\n");
    $info = $om->get(Workflow::class)->run($id, $dir . '/sample.txt', $dir . '/review.csv', 25, false);
    $check($info['suggestions'] === 1 && $info['published_run_id'] === (int)$published['id'], 'Missing category suggestion.');
    $review = file($dir . '/review.csv', FILE_IGNORE_NEW_LINES);
    $check(str_getcsv($review[1], ',', '"', '') === [$sku, '123'], 'Wrong SKU or category.');
    $check((fileperms($dir . '/review.csv') & 0077) === 0, 'Review is not private.');
    $check((int)$profiles->get($id)['revision'] === 1, 'The classifier changed the profile.');
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
    foreach ($ids as $id) {
        $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
    }
}
foreach ($paths as $path) {
    $check(!is_file($path), 'Unexpected surviving publication.');
}
$check(!is_dir($dir), 'The test directory was not removed.');
echo 'Library checks passed · ' . $checks . PHP_EOL;
