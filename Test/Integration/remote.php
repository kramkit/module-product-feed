<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Google;
use KramKit\ProductFeed\Model\Remote\GoogleAuth;
use KramKit\ProductFeed\Model\Remote\Http;
use KramKit\ProductFeed\Model\Remote\Ledger;
use KramKit\ProductFeed\Model\Remote\Meta;
use KramKit\ProductFeed\Model\Remote\Payload;
use KramKit\ProductFeed\Model\Remote\Service;
use KramKit\ProductFeed\Model\Remote\Upload;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Http\Message\RequestInterface;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Run from a disposable Magento test root with an active store ID.\n");
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$profiles = $om->get(Profiles::class);
$files = $om->get(Artifacts::class);
$store = (int)$argv[1];
$checks = 0;
$profile = 0;
$paths = [];
$check = static function (bool $passed, string $condition) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException($condition);
    }
    ++$checks;
};
$cleanup = static function () use (&$profile, $profiles): void {
    if ($profile > 0) {
        $id = $profile;
        $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
        $profile = 0;
    }
};
register_shutdown_function($cleanup);

try {
    $profile = $profiles->save([
        'name' => 'Remote integration fixture ' . bin2hex(random_bytes(5)),
        'format' => 'jsonl', 'store_id' => $store, 'repair_enabled' => 1, 'condition_confirmed' => 1, 'alerts' => 0,
    ]);
    $settings = new Connection(new DeploymentConfig($om->get(DeploymentConfig\Reader::class), [
        'kramkit_feed_remote' => [
            'merchant-fixture' => [
                'enabled' => true, 'automatic' => true, 'profile_id' => $profile, 'type' => 'google',
                'account' => '197', 'source' => '271', 'language' => 'en', 'label' => 'DE',
                'token_env' => 'FEED_INTEGRATION_OFFLINE_TOKEN',
                'repair_rejections' => true, 'repair_issue_codes' => ['fixture_price' => 'price'],
            ],
        ],
    ]));
    putenv('FEED_INTEGRATION_OFFLINE_TOKEN=local-test-token');
    $remoteOffers = [];
    $posts = [];
    $status = [];
    $deletes = [];
    $transport = static function (RequestInterface $request) use (&$remoteOffers, &$posts, &$deletes, &$status, $check): Response {
        $uri = $request->getUri();
        $check($uri->getHost() === 'merchantapi.googleapis.com', 'Unexpected API host.');
        $check($request->getHeaderLine('Authorization') === 'Bearer local-test-token', 'Wrong credential reference.');
        $response = [];
        if ($request->getMethod() === 'POST') {
            $check(str_ends_with($uri->getPath(), '/productInputs:insert'), 'Unexpected API write.');
            $input = json_decode((string)$request->getBody(), true, 16, JSON_THROW_ON_ERROR);
            $sku = $input['offerId'];
            $posts[] = $sku;
            $remoteOffers[$sku] = $input['productAttributes'];
            $response = ['name' => 'accounts/197/productInputs/test', 'offerId' => $sku];
        } elseif ($request->getMethod() === 'GET') {
            $sku = explode('~', basename($uri->getPath()), 3)[2];
            $response = [
                'offerId' => $sku, 'dataSource' => 'accounts/197/dataSources/271',
                'productAttributes' => $remoteOffers[$sku], 'productStatus' => $status,
            ];
        } elseif ($request->getMethod() === 'DELETE') {
            $sku = explode('~', basename($uri->getPath()), 3)[2];
            $deletes[] = $sku;
            unset($remoteOffers[$sku]);
            return new Response(204);
        } else {
            throw new RuntimeException('Unexpected request method in offline fixture.');
        }
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($response, JSON_THROW_ON_ERROR));
    };
    $mock = new MockHandler();
    for ($request = 0; $request < 25; $request++) {
        $mock->append($transport);
    }
    $http = new Http(new Client(['handler' => HandlerStack::create($mock)]));
    $resource = $om->get(ResourceConnection::class);
    $ledger = new Ledger($resource);
    $service = new Service(
        $settings, $profiles, $files, $om->get(LockManagerInterface::class), $ledger,
        new Payload(), new Google($http, new GoogleAuth($http)), new Meta($http), new Upload($http)
    );
    $check(count($service->automatic()) === 1, 'Enabled connection not scheduled.');
    $check($service->status($profile, 'merchant-fixture')['state'] === 'ready', 'Unexpected initial connection state.');

    $publish = static function (array $rows, bool $corrupt = false) use ($profiles, $files, $profile, $store, &$paths): int {
        return $profiles->locked($profile, static function (array $definition) use (
            $profiles, $files, $profile, $store, $rows, $corrupt, &$paths
        ): int {
            [$run] = $profiles->begin($definition, 'generate');
            $body = '';
            foreach ($rows as $row) {
                $body .= json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
            }
            foreach (['feed.jsonl', 'offers.jsonl'] as $kind) {
                $paths[] = $files->path($run, $kind);
                $stream = $files->create($run, $kind);
                try {
                    $bytes = $corrupt && $kind === 'offers.jsonl' ? str_replace('Veste', 'Parka', $body) : $body;
                    if (fwrite($stream, $bytes) !== strlen($bytes)) {
                        throw new RuntimeException('Fixture write failed.');
                    }
                } finally {
                    fclose($stream);
                }
            }
            $profiles->finish($profile, $run, 'published', [
                'store_id' => $store, 'channel' => 'google', 'format' => 'jsonl', 'full_at' => time(),
                'feed_hash' => hash('sha256', $body), 'offers_hash' => hash('sha256', $body),
            ]);
            return $run;
        });
    };
    $coat = [
        'id' => 'coat-01', 'title' => 'Veste beige', 'description' => 'Veste pour la mi-saison.',
        'link' => 'https://example.test/catalog/coat',
        'image_link' => 'https://example.test/catalog/coat.jpg',
        'price' => '29.95 EUR', 'availability' => 'in_stock', 'condition' => 'new',
    ];
    $spare = ['id' => 'coat-02', 'title' => 'Veste marine'] + $coat;
    $first = $publish([$coat, $spare]);
    $plan = $service->inspect($profile, 'merchant-fixture', 'coat-01', false);
    $check(!$posts && $plan['state'] === 'planned', 'Planning wrote a remote item.');
    $service->sync($profile, 'merchant-fixture', 'sync', 'coat-02');
    $check($posts === ['coat-02'], 'The pilot escaped the specified SKU.');
    $initial = $service->sync($profile, 'merchant-fixture');
    $check($initial['staged_run_id'] === $first && $initial['counts']['applied'] === 2, 'Baseline did not deliver both offers.');

    $same = $publish([$coat, $spare]);
    $service->sync($profile, 'merchant-fixture');
    $check(count($posts) === 2, 'Unchanged offers were resent.');

    $last = $publish([['availability' => 'out_of_stock', 'price' => '31.50 EUR'] + $coat]);
    $next = $service->sync($profile, 'merchant-fixture');
    $check($next['staged_run_id'] === $last && $next['counts']['applied'] === 1 && $next['counts']['absent'] === 1, 'Delta was not recorded.');
    $check(count($posts) === 3 && end($posts) === 'coat-01' && !$deletes, 'Delta wrote an unexpected SKU.');
    $check($remoteOffers['coat-01']['availability'] === 'OUT_OF_STOCK', 'Stock did not reach the Merchant API payload.');
    $check($remoteOffers['coat-01']['price']['amountMicros'] === '31500000', 'Price did not reach the Merchant API payload.');
    $observation = $service->reconcile($profile, 'merchant-fixture', 'coat-01');
    $check($observation['item']['observation']['result'] === 'matches', 'Per-SKU reconciliation failed.');
    try {
        $service->delete($profile, 'merchant-fixture', 'coat-01', 'coat-01');
        throw new RuntimeException('An active item was removed.');
    } catch (LocalizedException) {
        $check(!$deletes, 'Deletion request reached active SKU.');
    }
    $deleted = $service->delete($profile, 'merchant-fixture', 'coat-02', 'coat-02');
    $check($deleted['item']['state'] === 'deleted' && $deletes === ['coat-02'], 'Explicit deletion was not recorded.');

    $profiles->rollback($profile, (int)$profiles->get($profile)['revision'], $same, $last);
    $check($service->sync($profile, 'merchant-fixture')['state'] === 'rollback_hold', 'Older publication did not pause remote sync.');
    $check(count($posts) === 3, 'Rollback silently replayed older products.');
    $explicit = $service->sync($profile, 'merchant-fixture', 'baseline');
    $check($explicit['staged_run_id'] === $same && count($posts) === 5, 'Explicit rollback baseline was not applied.');

    $remote = (int)$ledger->connection($settings->all()['merchant-fixture'])['id'];
    $check($service->inspect($profile, 'merchant-fixture', 'coat-01', true)['state'] === 'review_unconfirmed',
        'Indeterminate Google review was reported as approval.');
    $status = ['destinationStatuses' => [['approvedCountries' => ['DE']]]];
    $check($service->inspect($profile, 'merchant-fixture', 'coat-01', true)['state'] === 'matched',
        'Matching, approved Google offer was not recognized.');
    $status = [
        'destinationStatuses' => [['disapprovedCountries' => ['DE']]],
        'itemLevelIssues' => [['code' => 'fixture_price', 'attribute' => 'price']],
    ];
    $remoteOffers['coat-01']['price']['amountMicros'] = '34000000';
    $check($service->inspect($profile, 'merchant-fixture', 'coat-01', true)['state'] === 'different',
        'The account rejected the SKU but verification passed.');
    for ($attempt = 0; $attempt < 2; ++$attempt) {
        $ledger->change($remote, 'coat-01', ['applied_at' => gmdate('Y-m-d H:i:s', time() - 900), 'observed_at' => null]);
        $remoteOffers['coat-01']['price']['amountMicros'] = '34000000';
        $service->sync($profile, 'merchant-fixture');
        $check(count($posts) === 6 && end($posts) === 'coat-01', 'Missing repair or repeated automatic repair.');
        if (!$attempt) {
            $check($remoteOffers['coat-01']['price']['amountMicros'] === '29950000', 'Repair did not restore approved price.');
        }
    }
    $status['itemLevelIssues'][0]['code'] = 'restricted_product';
    $ledger->change($remote, 'coat-02', ['applied_at' => gmdate('Y-m-d H:i:s', time() - 900), 'observed_at' => null]);
    $remoteOffers['coat-02']['price']['amountMicros'] = '18000000';
    $service->sync($profile, 'merchant-fixture');
    $check(count($posts) === 6, 'An unapproved diagnosis triggered a repair.');
    $publish([$coat, $spare], true);
    $invalid = $service->sync($profile, 'merchant-fixture');
    $check($invalid['state'] === 'invalid_feed' && $invalid['error_code'] === 'offer_snapshot_checksum_mismatch', 'Invalid artifact was staged.');
    $check($invalid['staged_run_id'] === $same && count($posts) === 6, 'Invalid snapshot replaced the accepted remote inventory.');
    $remoteId = (int)$ledger->connection($settings->all()['merchant-fixture'])['id'];
    $check($remoteId > 0, 'Missing remote ledger row.');
} finally {
    putenv('FEED_INTEGRATION_OFFLINE_TOKEN');
    $cleanup();
}

$connection = $resource->getConnection();
foreach (['kramkit_feed_remote' => 'id', 'kramkit_feed_remote_item' => 'remote_id'] as $table => $field) {
    $query = $connection->select()->from($resource->getTableName($table))->where("$field = ?", $remoteId);
    $check(!$connection->fetchRow($query), 'Remote ledger rows remain after profile cleanup.');
}
foreach ($paths as $path) {
    $check(!is_file($path), 'A publication fixture file remains after cleanup.');
}
echo "Passed $checks offline remote integration checks. Test profile, remote state and artifacts removed.\n";
