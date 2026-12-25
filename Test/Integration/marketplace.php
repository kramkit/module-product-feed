<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Attribution\Links;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Marketplace\Allocation;
use KramKit\ProductFeed\Model\Marketplace\Ebay;
use KramKit\ProductFeed\Model\Marketplace\Registry;
use KramKit\ProductFeed\Model\Marketplace\Sync;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use KramKit\ProductFeed\Model\Remote\Ledger;
use KramKit\ProductFeed\Model\Remote\Service;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Http\Message\RequestInterface;

if (PHP_SAPI !== 'cli' || !isset($argv[2]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Run from a disposable Magento root with a EUR store ID and one unique, managed SKU with at least three salable units.\n");
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$store = (int)$argv[1];
$sku = $argv[2];
$profiles = $om->get(Profiles::class);
$files = $om->get(Artifacts::class);
$pilot = $om->get(Pilot::class);
$ids = [];
$checks = 0;
$check = static function (bool $passed, string $message) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$blocked = static function (callable $action, string $reason) use ($check): void {
    try {
        $action();
    } catch (Failure $error) {
        $check($error->reason === $reason, 'Unexpected rejection: ' . $error->reason);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $reason);
};
$base = ['store_id' => $store, 'condition_confirmed' => 1, 'alerts' => 0, 'sku_prefix' => $sku];
$reader = $om->get(DeploymentConfig\Reader::class);
putenv('FEED_TEST_EBAY_TOKEN=fixture');
try {
    $ids[] = $id = $profiles->save($base + [
        'name' => 'Market fixture ' . bin2hex(random_bytes(6)),
        'channel' => 'ebay_sync', 'format' => 'jsonl', 'review_required' => 1, 'limit_to_salable' => 1,
        'mapping' => ['quantity' => '=3', 'marketplace_id' => '=12345'],
    ]);
    $allocate = $om->get(Allocation::class)->forProfile($profiles->get($id)['definition']);
    $check($allocate($sku, 3) === 3 && $allocate($sku, 999999999) < 999999999, 'Website cap or salable units were ignored.');
    $runner = $om->get(Runner::class);
    $run = $runner->execute($id, 'generate');
    $check($run['status'] === 'review', 'Expected review. ' . ($run['summary']['reason'] ?? ''));
    $check($pilot->run($id)['status'] === 'blocked', 'An unapproved snapshot passed the pilot.');
    $run = $runner->decide($id, 1, (int)$run['id'], true);
    $check($run['status'] === 'published' && $run['summary']['counts']['eligible'] === 1, 'Expected one approved SKU.');
    $diagnostic = $pilot->run($id);
    $check($diagnostic['status'] === 'ready', json_encode($diagnostic, JSON_THROW_ON_ERROR));

    $offer = [
        'sku' => $sku, 'offerId' => '12345', 'marketplaceId' => 'EBAY_DE',
        'status' => 'PUBLISHED', 'format' => 'FIXED_PRICE', 'availableQuantity' => 1,
        'pricingSummary' => ['price' => ['value' => '1.00', 'currency' => 'EUR']],
    ];
    $posts = $requests = 0;
    $handler = static function (RequestInterface $request) use (&$offer, &$requests, &$posts, $sku, $check): Response {
        ++$requests;
        $uri = $request->getUri();
        $check($uri->getHost() === 'api.sandbox.ebay.com' && $request->getHeaderLine('Authorization') === 'Bearer fixture',
            'Unexpected host or credential.');
        $path = $uri->getPath();
        if ($request->getMethod() === 'POST') {
            ++$posts;
            $check($path === '/sell/inventory/v1/bulk_update_price_quantity', 'Unexpected eBay write.');
            $body = json_decode((string)$request->getBody(), true, 16, JSON_THROW_ON_ERROR)['requests'][0];
            $entry = $body['offers'][0];
            $check($body['sku'] === $sku && $entry['offerId'] === '12345' && !isset($body['shipToLocationAvailability']),
                'Write escaped the selected offer.');
            $offer['pricingSummary']['price'] = $entry['price'];
            $offer['availableQuantity'] = $entry['availableQuantity'];
            $result = ['responses' => [['statusCode' => 200, 'offerId' => '12345', 'sku' => $sku]]];
        } elseif (str_ends_with($path, '/inventory_item/' . rawurlencode($sku))) {
            $result = ['sku' => $sku, 'availability' => ['shipToLocationAvailability' => ['quantity' => 5]]];
        } elseif (str_ends_with($path, '/offer/12345')) {
            $result = $offer;
        } else {
            throw new RuntimeException('Unexpected eBay request.');
        }
        return new Response(200, [], json_encode($result, JSON_THROW_ON_ERROR));
    };
    $mock = new MockHandler(array_fill(0, 35, $handler));
    $ebay = new Ebay(new Http(new Client(['handler' => HandlerStack::create($mock)])));
    $registry = $om->create(Registry::class, ['ebay' => $ebay]);
    $service = static function (bool $writes, ?Allocation $allocation = null) use ($om, $registry, $id, $reader): Service {
        $settings = new Connection(new DeploymentConfig($reader, ['kramkit_feed_remote' => [
            'fixture' => [
                'type' => 'ebay', 'enabled' => true, 'account' => 'shop-fixture', 'profile_id' => $id,
                'allow_writes' => $writes, 'automatic' => true, 'marketplace' => 'EBAY_DE',
                'environment' => 'sandbox', 'token_env' => 'FEED_TEST_EBAY_TOKEN',
            ],
        ]]), $registry);
        return $om->create(Service::class, [
            'settings' => $settings, 'market' => new Sync($registry, $om->get(Ledger::class), $allocation ?? $om->get(Allocation::class)),
        ]);
    };
    $api = $service(false);
    $plan = $api->inspect($id, 'fixture', $sku, false);
    $check($plan['command']['quantity'] === 3 && !$requests && !$api->automatic(), 'Plan sent a request or enabled writes.');
    $blocked(fn() => $api->sync($id, 'fixture'), 'marketplace_writes_disabled');
    $check($api->inspect($id, 'fixture', $sku, true)['state'] === 'different' && !$posts, 'Read-only comparison failed.');
    $api = $service(true);
    $blocked(fn() => $api->sync($id, 'fixture', 'sync', 'absent'), 'published_offer_unavailable');
    $depleted = new class extends Allocation {
        public function __construct()
        {
        }

        public function forProfile(array $definition): ?Closure
        {
            return static fn(string $product, int $cap): int => 0;
        }
    };
    $dry = $service(true, $depleted)->sync($id, 'fixture', 'sync', $sku);
    $check($dry['item']['error_code'] === 'allocation_changed' && !$posts,
        'Insufficient stock between approval and transmission did not stop the update.');
    $state = $api->sync($id, 'fixture', 'retry', $sku);
    $check($state['item']['state'] === 'applied' && $posts === 1, 'Readback failed to confirm a single write.');
    $check($api->inspect($id, 'fixture', $sku, true)['state'] === 'matched', 'Verified price or quantity differed.');
    $api->sync($id, 'fixture');
    $check($posts === 1, 'An unchanged offer was submitted twice.');
    $offer['availableQuantity'] = 2;
    $check($api->reconcile($id, 'fixture', $sku)['item']['state'] === 'confirming', 'Remote drift was hidden.');
    $offer['availableQuantity'] = 3;
    $check($api->reconcile($id, 'fixture', $sku)['item']['state'] === 'applied', 'Reconciliation failed.');
    $path = $files->path((int)$run['id'], 'offers.jsonl');
    file_put_contents($path, "\n", FILE_APPEND);
    $check($pilot->run($id)['status'] === 'blocked', 'Corrupted snapshot passed diagnostics.');
    $blocked(fn() => $api->sync($id, 'fixture'), 'marketplace_checksum_mismatch');
    $check($posts === 1, 'A damaged snapshot or reconciliation triggered a write.');

    $ids[] = $tracked = $profiles->save($base + [
        'name' => 'Repair fixture ' . bin2hex(random_bytes(6)), 'channel' => 'google',
        'repair_enabled' => 1, 'attribution_enabled' => 1, 'mapping' => ['gtin' => '=400-6381-333931'],
    ]);
    $check($runner->execute($tracked, 'generate')['status'] === 'failed', 'Unconfigured attribution was published.');
    $links = new Links(new Config(new DeploymentConfig($reader, [Config::ROOT => [
        'enabled' => true, 'signing_key' => bin2hex(random_bytes(32)),
        'stores' => [$store => ['consent_cookie' => 'fixture', 'consent_value' => 'yes']],
    ]])), $om->get(StoreManagerInterface::class));
    $published = $om->create(Runner::class, ['links' => $links])->execute($tracked, 'generate');
    $check($published['status'] === 'published' && $published['summary']['counts']['rescued_offers'] === 1,
        'GTIN repair or signed-link publication failed. ' . ($published['summary']['reason'] ?? ''));
    $row = json_decode(file_get_contents($files->path((int)$published['id'], 'offers.jsonl')), true, 16, JSON_THROW_ON_ERROR);
    parse_str((string)parse_url($row['link'], PHP_URL_QUERY), $params);
    $claim = $links->verify($params[Links::PARAMETER] ?? '', $store);
    $check($row['gtin'] === '4006381333931' && $claim['sku'] === $sku && $claim['profile_id'] === $tracked,
        'The final snapshot lost the corrected GTIN or campaign identity.');
} finally {
    putenv('FEED_TEST_EBAY_TOKEN');
    foreach (array_reverse($ids) as $id) {
        $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
    }
}
fwrite(STDOUT, "Marketplace, publication pilot and repair checks passed: {$checks}\n");
