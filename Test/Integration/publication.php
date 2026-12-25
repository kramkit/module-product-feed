<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Campaign\Report;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || !isset($argv[4]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Use a disposable test installation. Supply store ID, configurable child SKU, color source and gallery SKU.\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$files = $om->get(Artifacts::class);
$reports = $om->get(Report::class);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $operation) use ($check): void {
    try {
        $operation();
    } catch (LocalizedException) {
        $check(true, 'Expected rejection.');
        return;
    }
    throw new RuntimeException('An unsafe operation was accepted.');
};
$store = (int)$argv[1];
$sku = $argv[2];
$base = [
    'name' => 'Publication test ' . bin2hex(random_bytes(4)), 'store_id' => $store, 'sku_prefix' => $sku,
    'alerts' => 0, 'condition_confirmed' => 1, 'mapping' => ['color' => $argv[3], 'gtin' => ''],
    'experiment_key' => 'winter', 'experiment_title' => '{brand} {title}', 'utm_content' => '{cohort}',
    'utm_source' => 'partner', 'utm_campaign' => 'Café', 'supplement_mode' => 'override',
    'supplement_data' => "sku,brand\n$sku,Studio Å\nunused,Other\n", 'quality_limits' => 'brand=100',
];
$review = ['review_required' => 1, 'schedule_days' => '1,3,5', 'schedule_times' => '08:00,17:00',
    'schedule_zone' => 'Europe/Paris'] + $base;
$fast = ['refresh_minutes' => 2, 'interval' => 6, 'max_price_changes' => 100, 'max_stock_changes' => 100] + $base;
$chat = ['channel' => 'chatgpt', 'format' => 'jsonl',
    'mapping' => ['seller_name' => '=Studio', 'target_countries' => '=US,CA'] + $base['mapping']] + $base;
$reject(fn() => $profiles->validate(['refresh_minutes' => 2] + $review));
$reject(fn() => $profiles->validate(['stock' => 'in_stock'] + $fast));
$reject(fn() => $profiles->validate(['interval' => 1] + $review));
$reject(fn() => $profiles->validate(['quality_limits' => 'warehouse_id=90'] + $base));
$gallery = $runner->preview(['name' => 'Gallery sample', 'store_id' => $store, 'gallery_limit' => 2], $argv[4]);
$images = $gallery['samples'][0]['row']['additional_image_link'] ?? '';
$check($images !== '' && count(explode(',', $images)) <= 2, 'Choose a SKU with additional gallery images.');
$check(str_contains($gallery['output'], 'g:additional_image_link'), 'Missing gallery output.');
$reject(fn() => $profiles->validate(['image_max_edge' => 1] + $base));
$sized = $runner->preview(['name' => 'Sized images', 'store_id' => $store,
    'gallery_limit' => 2, 'image_max_edge' => 600], $argv[4]);
$sizedRow = $sized['samples'][0]['row'];
$check($sizedRow['image_link'] !== $gallery['samples'][0]['row']['image_link'], 'Image cache URL missing.');
$check($sizedRow['additional_image_link'] !== $images, 'Gallery size was ignored.');
foreach (explode(',', $sizedRow['image_link'] . ',' . $sizedRow['additional_image_link']) as $url) {
    $check(str_contains($url, '/cache/') || str_contains($url, 'width=600'), 'Unexpected sized media path.');
}
$preview = $runner->preview($chat, $sku);
$check($preview['counts']['eligible'] === 1, 'Expected one discovery variant. ' . json_encode($preview['codes']));
$row = json_decode($preview['output'], true, 8, JSON_THROW_ON_ERROR);
$check($row['target_countries'] === ['US', 'CA'] && $row['listing_has_variations'] === true, 'Lossy destination or flag.');
$check($row['brand'] === 'Studio Å' && $row['seller_name'] === 'Studio' && $row['item_id'] === $sku, 'Wrong SKU join.');
$check(isset($row['variant_dict']['size'], $row['variant_dict']['color']), 'Missing variant selections.');
$check(str_contains($row['url'], 'utm_campaign=Caf%C3%A9') && str_contains($row['url'], 'utm_source=partner'), 'Missing campaign tags.');
$check($preview['supplement']['unused'] === 1 && $preview['supplement']['matched'] === 1, 'Wrong join coverage.');
$ids = $paths = [];
$generate = static function (int $id, string $status) use ($runner, $check): array {
    $run = $runner->execute($id, 'generate');
    $check($run['status'] === $status, 'Expected ' . $status . ', got ' . $run['status'] . ' ' . ($run['summary']['reason'] ?? ''));
    return $run;
};
try {
    $id = $ids[] = $profiles->save($review);
    $check(!empty($profiles->get($id)['next_run']), 'Missing UTC schedule.');
    $listed = array_column($profiles->all(), null, 'id')[$id];
    $check(!isset($listed['definition']['supplement_data']) && $profiles->get($id)['definition']['supplement_data'] !== '', 'List leaked supplemental rows.');
    $a = $generate($id, 'review');
    $check(!$profiles->get($id)['published_id'] && !$files->intact($a) && $files->intact($a, true), 'Review became public.');
    $reject(fn() => $profiles->task($id, 1, 'rotate'));
    $b = $generate($id, 'review');
    $reject(fn() => $runner->decide($id, 1, (int)$a['id'], true));
    $runner->decide($id, 1, (int)$a['id'], false);
    $check($profiles->run((int)$a['id'])['status'] === 'declined', 'Declined candidate survived.');
    $runner->decide($id, 1, (int)$b['id'], true);
    $active = $profiles->run((int)$b['id']);
    $check($files->intact($active), 'Approved file unavailable.');
    $paths[] = $published = $files->download($active, 'feed');
    $metrics = "sku,impressions,clicks,revenue,spend,currency\n$sku,500,20,120,30,EUR\nOther,0,0,,,\n";
    $report = $reports->fromEditor($id, (int)$b['id'], $metrics);
    $check($report['unmatched_metric_offers'] === 1 && $report['ctr_gap_percentage_points'] === null, 'Missing metrics became zero.');
    $measured = array_values(array_filter($report['cohorts'], static fn(array $row) => $row['offers']))[0];
    $check($measured['ctr_percent'] === 4.0 && $measured['money_by_currency']['EUR']['roas'] === 4.0, 'Incorrect campaign rates.');
    $reject(fn() => $reports->fromEditor($id, (int)$a['id'], $metrics));
    $reject(fn() => $reports->fromEditor($id, (int)$b['id'], "sku,clicks\nX,1\nX,2"));
    $link = $profiles->task($id, 1, 'rotate');
    parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
    $c = $generate($id, 'review');
    $check($profiles->fetch($id, $query['token'], $store) === $published, 'Review replaced an active fetch URL.');
    $paths[] = $candidate = $files->download($c, 'feed');
    file_put_contents($candidate, 'damaged', FILE_APPEND);
    $reject(fn() => $runner->decide($id, 1, (int)$c['id'], true));
    $d = $generate($id, 'review');
    $profiles->save(['quality_limits' => 'gtin=100', 'experiment_key' => 'spring'] + $review, $id, 1);
    $reject(fn() => $runner->decide($id, 2, (int)$d['id'], true));
    $blocked = $generate($id, 'blocked');
    $check($blocked['summary']['quality']['below'] === ['gtin' => 100], 'Quality gate missed a required threshold.');
    $check($profiles->fetch($id, $query['token'], $store) === $published, 'A blocked file replaced the publication.');
    $check($reports->run($id, null, null, null, null)['experiment_key'] === 'winter', 'Report used unpublished settings.');

    $discovery = $ids[] = $profiles->save($chat);
    $run = $generate($discovery, 'published');
    $paths[] = $path = $files->download($run, 'feed');
    $check(file_get_contents($path) === $preview['output'], 'Discovery preview differs from publication.');

    $id = $ids[] = $profiles->save($fast);
    $check($runner->refresh($id)['status'] === 'skipped', 'Refresh without a baseline.');
    $full = $generate($id, 'published');
    $check($runner->refresh($id, true)['status'] === 'skipped', 'Repeated automatic refresh.');
    $same = $runner->refresh($id);
    $check($same['status'] === 'unchanged', 'Unexpected refresh. ' . json_encode([$same['status'], $same['summary']['reason'] ?? '', $same['summary']['comparison'] ?? []]));
    $check((int)$profiles->get($id)['published_id'] === (int)$full['id'], 'Identical data replaced the publication.');
    $check(!str_contains(file_get_contents($files->download($full, 'feed')), '_entity_id'), 'Private reference leaked.');

    // Model a stale indexed value entirely in this disposable profile. Never alter the store catalog.
    $snapshot = $files->path((int)$full['id'], 'offers.jsonl');
    $offer = json_decode(file_get_contents($snapshot), true, 8, JSON_THROW_ON_ERROR);
    $old = $offer['availability'] === 'in_stock' ? 'out_of_stock' : 'in_stock';
    $offer['availability'] = $old;
    $offer['price'] = '9999.99 ' . substr($offer['price'], -3);
    unset($offer['sale_price']);
    $profiles->locked($id, static function (array $profile) use ($profiles, $files, $full, $offer, $id): void {
        [$runId] = $profiles->begin($profile, 'generate');
        $summary = $full['summary'];
        $stream = $files->create($runId, 'offers.jsonl');
        fwrite($stream, json_encode($offer, JSON_THROW_ON_ERROR) . "\n");
        fclose($stream);
        $summary['offers_hash'] = hash_file('sha256', $files->path($runId, 'offers.jsonl'));
        $feed = $files->create($runId, 'feed.xml');
        $writer = new \KramKit\ProductFeed\Model\Channel\Writer();
        $writer->open($feed, 'google', 'xml', 'Fixture', 'https://shop.example/');
        $writer->write($offer);
        $writer->close();
        fclose($feed);
        $summary['feed_hash'] = hash_file('sha256', $files->path($runId, 'feed.xml'));
        $profiles->finish($id, $runId, 'published', $summary);
    });
    $updated = $runner->refresh($id);
    $check($updated['status'] === 'published', 'Index delta not published.');
    $diff = $updated['summary']['comparison'];
    $check($diff['stock'] === 1 && $diff['price'] === 1 && $diff['updated'] === 1, 'Incorrect delta.');
    $check($updated['summary']['feed_hash'] === $full['summary']['feed_hash'], 'Refresh differs from native full generation.');
    $check($updated['summary']['full_at'] === $full['summary']['full_at'], 'Refresh extended its own lifetime.');
    $profiles->save($fast, $id, 1);
    $check($runner->refresh($id)['status'] === 'skipped', 'Refresh reused an outdated profile.');
} finally {
    foreach ($ids as $id) {
        $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
    }
}
foreach ($paths as $path) {
    $check(!is_file($path), 'An expired file was left behind.');
}
echo 'Publication checks passed · ' . $checks . PHP_EOL;
