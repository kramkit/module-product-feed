<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Monitor;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Run from a disposable Magento test root with an active store ID and optional color attribute code.\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$files = $om->get(Artifacts::class);
$stores = $om->get(StoreManagerInterface::class);
$originalStore = $stores->getStore()->getId();
$store = (int)$argv[1];
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $call) use ($check): void {
    try {
        $call();
    } catch (LocalizedException) {
        $check(true, 'Expected refusal');
        return;
    }
    throw new RuntimeException('An invalid action succeeded.');
};
$input = [
    'name' => 'Catalog test ' . bin2hex(random_bytes(6)),
    'store_id' => $store, 'condition_confirmed' => 1, 'alerts' => 0,
    'mapping' => ['brand' => '=Example brand', 'custom_label_0' => '=Été 東京'],
];
if (isset($argv[2])) {
    $input['mapping']['color'] = $argv[2];
}
$id = 0;
$cleanup = static function () use (&$id, $profiles): void {
    if ($id) {
        $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
        $id = 0;
    }
};
register_shutdown_function($cleanup);
$paths = [];
try {
    $id = $profiles->save($input);
    $check($profiles->get($id)['next_run'] === null, 'A new profile should be manual.');
    $reject(fn() => $profiles->task($id, 1, 'rotate'));
    $reject(fn() => $profiles->save($input, $id, 2));
    $check($runner->execute($id) === null, 'Unscheduled work ran.');
    $preview = $runner->preview($input);
    $check($preview['counts']['scanned'] <= 50 && count($preview['samples']) <= 12, 'Preview limit failed.');
    $check(!$profiles->history($id), 'Preview wrote history.');
    $check($originalStore === $stores->getStore()->getId(), 'Preview leaked store scope.');
    $revision = 1;
    foreach (['google', 'meta'] as $channel) {
        foreach (['xml', 'csv'] as $format) {
            $d = $input + compact('channel', 'format');
            $profiles->save($d, $id, $revision++);
            $check(!$profiles->get($id)['has_url'], 'A channel or format change retained a token.');
            $profiles->task($id, $revision, 'generate');
            $check(in_array($id, $profiles->due()), 'The queue did not expose this profile.');
            $reject(fn() => $profiles->task($id, $revision, 'audit'));
            $start = hrtime(true);
            $run = $runner->execute($id);
            $ms = round((hrtime(true) - $start) / 1e6, 1);
            $check($run['status'] === 'published', 'No eligible offers. ' . ($run['summary']['reason'] ?? ''));
            $check($runner->execute($id) === null, 'Queue was not consumed.');
            $check($originalStore === $stores->getStore()->getId(), 'Worker leaked store scope.');
            $path = $paths[] = $files->download($run, 'feed');
            $report = $paths[] = $files->download($run, 'report');
            $check(fileperms($path) % 512 === 0600 && fileperms($report) % 512 === 0600, 'File permissions failed.');
            $check(is_file($report) && filesize($report) > 0, 'Missing audit report.');
            $expected = $run['summary']['counts']['eligible'];
            $ids = [];
            $groups = 0;
            if ($format === 'xml') {
                $xml = new DOMDocument();
                $check($xml->load($path, LIBXML_NONET), 'Bad XML.');
                $xpath = new DOMXPath($xml);
                $xpath->registerNamespace('g', 'http://base.google.com/ns/1.0');
                foreach ($xpath->query('/rss/channel/item') as $item) {
                    $ids[] = $xpath->evaluate('string(g:id)', $item);
                    $groups += (int)($xpath->evaluate('string(g:item_group_id)', $item) !== '');
                    if ($xpath->evaluate('string(g:custom_label_0)', $item) !== 'Été 東京') {
                        throw new RuntimeException('XML text was altered.');
                    }
                }
                unset($item, $xpath, $xml);
            } else {
                $stream = fopen($path, 'rb');
                $columns = fgetcsv($stream, escape: '');
                while (($row = fgetcsv($stream, escape: '')) !== false) {
                    $values = array_combine($columns, $row);
                    $ids[] = $values['id'];
                    $groups += (int)($values['item_group_id'] !== '');
                    if ($values['custom_label_0'] !== 'Été 東京') {
                        throw new RuntimeException('CSV text was altered.');
                    }
                }
                fclose($stream);
            }
            $check(count($ids) === $expected && count(array_unique($ids)) === $expected, 'Offer mismatch.');
            $check(!in_array('', $ids, true), 'An offer ID is blank.');
            $check((int)$profiles->get($id)['published_id'] === (int)$run['id'], 'Incorrect current file.');
            $link = $profiles->task($id, $revision, 'rotate');
            parse_str(parse_url($link, PHP_URL_QUERY), $params);
            $check(str_starts_with($link, 'https://'), 'Insecure URL.');
            $check(!isset($profiles->get($id)['access_hash']), 'Token digest was exposed.');
            $check($profiles->fetch($id, $params['token'], $store) === $path, 'Wrong feed.');
            $reject(fn() => $profiles->fetch($id, $params['token'], 0));
            $reject(fn() => $profiles->fetch($id, str_repeat('x', 64), $store));
            $reject(fn() => $files->download($run, '../../etc'));
            $profiles->task($id, $revision, 'rotate');
            $reject(fn() => $profiles->fetch($id, $params['token'], $store));
            echo json_encode([
                'channel' => $channel, 'format' => $format, 'ms' => $ms, 'bytes' => filesize($path),
                'variants' => $groups, 'counts' => $run['summary']['counts'],
            ], JSON_THROW_ON_ERROR) . PHP_EOL;
        }
    }
    $snapshot = hash_file('sha256', $path);
    $profiles->save(['sku_prefix' => 'no-match-' . bin2hex(random_bytes(10))] + $d, $id, $revision++);
    $blocked = $runner->execute($id, 'generate');
    $check($blocked['status'] === 'blocked', 'Empty file replaced a published feed.');
    $reject(fn() => $files->download($blocked, 'feed'));
    $paths[] = $files->download($blocked, 'report');
    $check((int)$profiles->get($id)['published_id'] === (int)$run['id'], 'Last good file changed.');
    $check(hash_file('sha256', $path) === $snapshot, 'Existing file was overwritten.');
    $profiles->task($id, $revision, 'audit');
    $audit = $runner->execute($id);
    $check($audit['status'] === 'audited', 'Audit failed.');
    $paths[] = $files->download($audit, 'report');
    $reject(fn() => $files->download($audit, 'feed'));
    $profiles->task($id, $revision, 'revoke');
    $check(!$profiles->get($id)['has_url'], 'Revocation failed.');
    $profiles->save(['interval' => 1] + $d, $id, $revision++);
    $check($profiles->get($id)['next_run'] > gmdate('Y-m-d H:i:s'), 'No scheduled time.');
    $check(count($profiles->history($id)) === 6, 'Unexpected history size.');
    $check(count($profiles->versions($id)) === $revision, 'Missing revision history.');
    $previous = (int)$run['id'];
    $replacement = $runner->execute($id, 'generate');
    $check($files->intact($replacement), 'Replacement did not verify.');
    $check($replacement['summary']['comparison']['unchanged'] === $expected, 'Unexpected change on identical input.');
    $check(!is_file($files->path((int)$replacement['id'], 'buffer.db')), 'Checkpoint was not cleared.');
    $profiles->rollback($id, $revision, $previous, (int)$replacement['id']);
    $check((int)$profiles->get($id)['published_id'] === $previous, 'Rollback failed.');
    $check($profiles->get($id)['next_run'] === null, 'Rollback must pause the schedule.');
    $reject(fn() => $profiles->rollback($id, $revision, (int)$audit['id']));
    $profiles->rollback($id, $revision, (int)$replacement['id'], $previous);
    $monitor = $om->get(Monitor::class);
    $corrupt = $files->download($replacement, 'feed');
    file_put_contents($corrupt, 'truncated');
    $check(!$files->intact($replacement), 'Damaged publication verified.');
    $reject(fn() => $files->download($replacement, 'feed'));
    $check(in_array('damaged', $monitor->health($id)['issues'][$id] ?? [], true), 'Missed damaged publication.');
    $monitor->check($id);
    $check((int)$profiles->get($id)['published_id'] === $previous, 'Recovery did not restore the previous valid file.');
    $check($monitor->health($id)['healthy'], 'Recovery did not clear the failure.');
    $reject(fn() => $profiles->rollback($id, $revision, (int)$replacement['id']));
    $exactSku = $argv[3] ?? null;
    if ($exactSku !== null) {
        $profiles->save(['sku_prefix' => $exactSku] + $d, $id, $revision++);
        $single = $runner->execute($id, 'generate');
        $info = $single['summary'];
        $check($single['status'] === 'blocked' && $info['counts']['eligible'] === 1, 'A one-offer replacement escaped the guard.');
        $check($info['coverage'] == 100 && $info['comparison']['removed'] === $expected - 1, 'Incorrect removal count.');
        $check((int)$profiles->get($id)['published_id'] === $previous, 'Truncated replacement went live.');
        $paths[] = $files->download($single, 'changes');
        echo json_encode(['guard' => $single['status'], 'coverage' => $info['coverage'], 'changes' => $info['comparison']]) . PHP_EOL;
    }
    $profiles->restore($id, $revision++, 5);
    $check($profiles->get($id)['definition']['sku_prefix'] === '', 'Revision restore failed.');
    $profiles->save(['condition_confirmed' => 0] + $d, $id, $revision++);
    $unconfirmed = $runner->execute($id, 'generate');
    $check($unconfirmed['status'] === 'blocked', 'Unconfirmed new condition was published.');
    $profiles->save(['mapping' => ['gtin' => '=123', 'brand' => '=Example']] + $d, $id, $revision++);
    $start = $profiles->locked($id, fn($profile) => $profiles->begin($profile, 'generate', true));
    $check(in_array($id, $profiles->due()), 'An interrupted run was never reconsidered.');
    $resumed = $runner->execute($id);
    $check((int)$resumed['id'] === $start[0] && $resumed['summary']['strict'], 'Lost strict mode after restart.');
    $check($resumed['status'] === 'blocked' && $resumed['summary']['counts']['errors'] > 0, 'Strict publication failed.');
    foreach (['tsv', 'json', 'jsonl'] as $format) {
        $profiles->save(['format' => $format] + $d, $id, $revision++);
        $result = $runner->execute($id, 'generate');
        $check($files->intact($result) && $result['summary']['counts']['eligible'] === $expected, 'Bad ' . $format);
        $paths[] = $files->download($result, 'feed');
        $paths[] = $files->path((int)$result['id'], 'offers.jsonl');
    }
    $savedId = $id;
} finally {
    $cleanup();
}
$check(!$profiles->versions($savedId), 'Revisions were not deleted.');
$check(!$profiles->history($savedId), 'History was not deleted.');
$reject(fn() => $profiles->get($savedId));
foreach ($paths as $path) {
    $check(!file_exists($path), 'A test file was left behind.');
}
echo "Passed $checks integration checks. Test profile, history and files removed.\n";
