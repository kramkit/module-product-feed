<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php') || !isset($argv[2]) || !ctype_digit($argv[1])) {
    exit("Run from a disposable Magento root with a store ID and a color mapping.\n");
}
require_once 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$artifacts = $om->get(Artifacts::class);
$cases = [['google', 'xml'], ['google', 'csv'], ['meta', 'xml'], ['meta', 'csv'], ['google', 'csv', 'custom']];
if (($argv[3] ?? '') === 'reverse') {
    $cases = array_reverse($cases);
}
foreach ($cases as $case) {
    [$channel, $format] = $case;
    $definition = [
        'name' => 'Performance sample', 'store_id' => (int)$argv[1],
        'channel' => $channel, 'format' => $format, 'alerts' => 0, 'condition_confirmed' => 1,
        'mapping' => ['color' => $argv[2], 'brand' => '=Example brand', 'custom_label_0' => '=Été 東京'],
    ];
    if (isset($case[2])) {
        $definition['layout'] = json_encode(['delimiter' => '|', 'fields' => [
            'id' => 'SKU', 'title' => 'Name', 'description' => 'Details', 'link' => 'URL',
            'image_link' => 'Photo', 'availability' => 'Availability', 'price' => 'Price', 'brand' => 'Brand',
            'condition' => 'Condition', 'item_group_id' => 'Parent', 'color' => 'Color', 'size' => 'Size',
        ]], JSON_THROW_ON_ERROR);
    }
    $id = $profiles->save($definition);
    try {
        $hashes = [];
        foreach (['warmup', 'repeat'] as $phase) {
            memory_reset_peak_usage();
            $start = hrtime(true);
            $run = $runner->execute($id, 'generate');
            $elapsed = (hrtime(true) - $start) / 1e6;
            $peak = memory_get_peak_usage(true);
            $s = $run['summary'];
            if ($run['status'] !== 'published' || !$artifacts->intact($run) || !$s['counts']['eligible']) {
                throw new RuntimeException('The benchmark requires an intact publication with eligible products.');
            }
            $feed = $artifacts->download($run, 'feed');
            $checks = [$s['feed_hash'], $s['offers_hash'], hash_file('sha256', $artifacts->download($run, 'report'))];
            if ($phase === 'warmup') {
                $hashes = $checks;
                continue;
            }
            if ($checks !== $hashes || ($s['comparison']['unchanged'] ?? 0) !== $s['counts']['eligible']) {
                throw new RuntimeException('The catalog or output changed during the benchmark.');
            }
            echo json_encode([
                'case' => implode('_', $case), 'ms' => round($elapsed, 3),
                'peak' => $peak, 'bytes' => filesize($feed), 'scanned' => $s['counts']['scanned'],
                'offers' => $s['counts']['eligible'], 'errors' => $s['counts']['errors'],
                'warnings' => $s['counts']['warnings'], 'variants' => $s['counts']['variants'],
                'feed' => $checks[0], 'snapshot' => $checks[1], 'audit' => $checks[2],
            ], JSON_THROW_ON_ERROR) . PHP_EOL;
        }
    } finally {
        $profiles->task($id, 1, 'delete');
    }
}
