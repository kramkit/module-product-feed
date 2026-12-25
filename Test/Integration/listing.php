<?php

declare(strict_types=1);

use KramKit\ProductFeed\Cron\Listings;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Listing\Journal;
use KramKit\ProductFeed\Model\Listing\References;
use KramKit\ProductFeed\Model\Listing\Snapshot;
use KramKit\ProductFeed\Model\Listing\Provider;
use KramKit\ProductFeed\Model\Listing\Providers;
use KramKit\ProductFeed\Model\Listing\Workflow;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Marketplace\Registry;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || !isset($argv[2]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Run from a disposable Magento root with a EUR store and one unique, managed SKU with three salable units.\n");
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$sku = $argv[2];
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$journal = $om->get(Journal::class);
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
$provider = new class implements Provider {
    public int $writes = 0;
    public bool $interrupt = false;

    public function plan(array $settings, array $row): array
    {
        return Offer::values($row, 'EUR') + ['label' => $settings['listing']['label']];
    }

    public function check(array $settings, array $plan): array
    {
        return ['state' => 'ready', 'code' => 'preflight_passed'];
    }

    public function advance(array $settings, array $plan, array $receipt): array
    {
        ++$this->writes;
        if ($this->interrupt) {
            throw new Failure('transport_unavailable');
        }
        return empty($receipt)
            ? ['state' => 'pending', 'code' => 'offer_created', 'receipt' => ['offer_id' => '12345']]
            : ['state' => 'active', 'code' => 'accepted', 'receipt' => $receipt + ['listing_id' => '123456']];
    }

    public function observe(array $settings, array $plan, array $receipt): array
    {
        $state = !empty($receipt['interrupted']) ? 'unconfirmed' :
            (isset($receipt['listing_id']) ? 'active' : 'action_required');
        return ['state' => $state, 'code' => 'readback', 'receipt' => $receipt];
    }
};
$providers = new class ($provider) extends Providers {
    public function __construct(private readonly Provider $provider)
    {
    }

    public function get(string $type): Provider
    {
        return $this->provider;
    }
};
$id = $profiles->save([
    'schedule_cron' => '0 7 * * MON', 'name' => 'Listing fixture ' . bin2hex(random_bytes(6)), 'channel' => 'ebay_listing',
    'format' => 'jsonl', 'store_id' => (int)$argv[1], 'sku_prefix' => $sku, 'condition_confirmed' => 1,
    'alerts' => 0, 'mapping' => ['quantity' => '=3', 'color' => '=Black', 'size' => '=XS', 'material' => '=Cotton', 'pattern' => '=Plain', 'gtin' => '=4006381333931'],
    'listing_data' => '{"defaults":{"label":"Approved {{id}}"}}',
]);
try {
    $check(str_ends_with($profiles->get($id)['next_run'], '07:00:00'), 'Cron slot was not saved.');
    $base = [
        'type' => 'ebay', 'enabled' => true, 'profile_id' => $id, 'environment' => 'sandbox',
        'marketplace' => 'EBAY_DE', 'account' => 'shop-fixture', 'token_env' => 'FEED_TEST_EBAY_TOKEN',
        'allow_create' => true, 'allow_writes' => true,
        'listing' => [
            'category_id' => '123', 'reserved_sku' => true, 'merchant_location_key' => 'warehouse',
            'fulfillment_policy_id' => '101', 'payment_policy_id' => '202', 'return_policy_id' => '303',
            'sell_variant_individually' => true, 'variant_aspects' => ['color' => 'Farbe', 'size' => 'Größe', 'material' => 'Material', 'pattern' => 'Muster'],
        ],
    ];
    $connect = static fn(array $changes) => new Connection(
        new DeploymentConfig($om->get(DeploymentConfig\Reader::class), ['kramkit_feed_remote' => ['fixture' => $changes + $base]]),
        $om->get(Registry::class)
    );
    $connection = $connect([]);
    $target = $connection->all()['fixture']['fingerprint'];
    $create = static fn(array $changes = []) => $om->create(Workflow::class, [
        'connections' => $connect($changes), 'providers' => $providers,
    ]);
    $flow = $create();
    $run = $runner->execute($id, 'generate');
    $check($run['status'] === 'review', 'Expected review. ' . json_encode($run['summary'], JSON_THROW_ON_ERROR));
    $blocked(fn() => $flow->execute('plan', $id, 'fixture', $sku), 'publication_missing');
    $run = $runner->decide($id, 1, (int)$run['id'], true);
    $check($run['status'] === 'published' && $run['summary']['counts']['eligible'] === 1, 'Approval failed.');
    $snapshot = $om->get(Snapshot::class);
    $listing = $profiles->get($id);
    $approved = $snapshot->read($listing, 'ebay', [$sku])[$sku];
    $blocked(fn() => $snapshot->assertCurrent($listing, ['price' => '999999.99 EUR'] + $approved), 'listing_catalog_changed');
    $blocked(fn() => $snapshot->assertCurrent($listing, ['id' => 'MISSING-' . bin2hex(random_bytes(5))] + $approved), 'listing_no_longer_eligible');
    $incomplete = $base['listing'];
    unset($incomplete['variant_aspects']['material']);
    $invalid = $om->create(Workflow::class, ['connections' => $connect(['listing' => $incomplete])]);
    $blocked(fn() => $invalid->execute('plan', $id, 'fixture', $sku), 'ebay_variant_aspect_mapping_required');
    $actual = $om->create(Workflow::class, ['connections' => $connection])->execute('plan', $id, 'fixture', $sku);
    $check($actual['command']['offer']['sku'] === $sku && $actual['command']['quantity'] === 3, 'Unexpected seller payload.');
    $check($flow->execute('status', $id, 'fixture', $sku)['state'] === 'not_started', 'Plan created an operation.');
    $plan = $flow->execute('plan', $id, 'fixture', $sku);
    $check($plan['command']['label'] === 'Approved ' . $sku, 'Approved placeholder mismatch.');
    $first = $plan['confirm'];
    $check($flow->execute('check', $id, 'fixture', $sku)['confirm'] === $first, 'Preflight changed the confirmation.');
    $blocked(fn() => $flow->batch('check', $id, 'fixture', [['sku' => $sku], ['sku' => $sku]]), 'invalid_listing_selection');
    $blocked(fn() => $flow->execute('advance', $id, 'fixture', $sku, str_repeat('0', 64)), 'listing_confirmation_stale');
    $blocked(fn() => $create(['allow_create' => false])->execute('advance', $id, 'fixture', $sku, $first), 'listing_creation_disabled');
    $blocked(fn() => $create(['account' => 'other'])->execute('advance', $id, 'fixture', $sku, $first), 'listing_confirmation_stale');
    $check(!$provider->writes, 'A rejected request reached the seller.');
    $check($flow->execute('advance', $id, 'fixture', $sku, $first)['state'] === 'pending', 'Expected pending.');
    $blocked(fn() => $flow->execute('advance', $id, 'fixture', $sku, $first), 'listing_operation_not_ready');
    $resource = $om->get(Magento\Framework\App\ResourceConnection::class);
    $resource->getConnection()->update($resource->getTableName('kramkit_feed_listing'), [
        'next_check' => gmdate('Y-m-d H:i:s', time() - 2),
    ], ['profile_id = ?' => $id, 'fingerprint = ?' => $target]);
    $om->create(Listings::class, ['connections' => $connection, 'workflow' => $flow])->execute();
    $check(count($journal->recent($id, $target, true)) === 1, 'Disabled polling touched a receipt.');
    $poll = $om->create(Listings::class, ['connections' => $connect(['observe_listings' => true]), 'workflow' => $flow]);
    $poll->execute();
    $check($flow->execute('status', $id, 'fixture', $sku)['state'] === 'action_required', 'Step was skipped.');
    $poll->execute();
    $check(!$journal->recent($id, $target, true) && $provider->writes === 1, 'Polling must stop before a write.');
    $next = $flow->execute('plan', $id, 'fixture', $sku)['confirm'];
    $check($next !== $first, 'The first confirmation was reused.');
    $blocked(fn() => $flow->execute('advance', $id, 'fixture', $sku, $first), 'listing_confirmation_stale');
    $saved = $flow->execute('advance', $id, 'fixture', $sku, $next);
    $check($saved['state'] === 'pending' && $saved['code'] === 'listing_requires_independent_readback', 'Premature success.');
    $active = $flow->execute('observe', $id, 'fixture', $sku);
    $check($active['state'] === 'active' && count($active['history']) === 6, 'No final readback history.');
    $check($flow->execute('observe', $id, 'fixture', $sku)['observation']['state'] === 'active', 'Missing current observation.');
    $check($flow->dashboard($id, 'ebay_listing')['fixture']['recent'][0]['state'] === 'active', 'Missing dashboard entry.');
    $check($flow->execute('plan', $id, 'fixture', $sku)['confirm'] === null && $provider->writes === 2, 'Duplicate allowed.');
    $sync = $profiles->save([
        'name' => 'Sync fixture ' . bin2hex(random_bytes(5)), 'channel' => 'ebay_sync', 'format' => 'jsonl',
        'store_id' => (int)$argv[1], 'sku_prefix' => $sku, 'condition_confirmed' => 1, 'alerts' => 0,
        'listing_source' => 'fixture', 'mapping' => ['quantity' => '=2'],
    ]);
    try {
        $update = $connect(['profile_id' => $sync, 'listing_profile_id' => $id]);
        $references = $om->create(References::class, ['connections' => $update]);
        $service = $om->create(Runner::class, ['references' => $references]);
        $published = $service->execute($sync, 'generate');
        $check($published['status'] === 'published' && $published['summary']['counts']['eligible'] === 1,
            'Active seller handoff failed. ' . ($published['summary']['reason'] ?? ''));
        $settings = $update->all()['fixture'];
        $profile = $profiles->get($sync);
        References::verify($settings, $profile, $published);
        $row = json_decode(file_get_contents($om->get(Artifacts::class)->path((int)$published['id'], 'offers.jsonl')),
            true, 16, JSON_THROW_ON_ERROR);
        $command = $om->get(Registry::class)->get('ebay')->plan($settings, $row);
        $check($command['offer_id'] === '12345' && $command['quantity'] === 2, 'Wrong offer or allocated quantity.');
        $blocked(fn() => References::verify(['fingerprint' => 'other'] + $settings, $profile, $published), 'listing_source_changed');
        $check(!$journal->active($id, $target, 0, [$sku]), 'The handoff crossed store views.');
    } finally {
        $profiles->task($sync, 1, 'delete');
    }
    $provider->interrupt = true;
    $lost = $create(['account' => 'other']);
    $token = $lost->execute('plan', $id, 'fixture', $sku)['confirm'];
    $check($lost->execute('advance', $id, 'fixture', $sku, $token)['state'] === 'unconfirmed', 'Lost write treated as safe.');
    $check($lost->execute('observe', $id, 'fixture', $sku)['receipt']['interrupted'] === true, 'Recovery lost its context.');
    $blocked(fn() => $lost->execute('advance', $id, 'fixture', $sku, $token), 'listing_operation_not_ready');
    $crashTarget = $connect(['account' => 'crash'])->all()['fixture']['fingerprint'];
    $journal->record(['fingerprint' => $crashTarget] + $journal->find($target, $sku), null,
        'advance', 'submitting', 'listing_submission_started', []);
    $crash = $create(['account' => 'crash']);
    $check($crash->execute('observe', $id, 'fixture', $sku)['state'] === 'unconfirmed', 'Crash recovery skipped observation.');
    $check($crash->execute('plan', $id, 'fixture', $sku)['confirm'] === null && $provider->writes === 3, 'Crash enabled replay.');
    $path = $om->get(Artifacts::class)->path((int)$run['id'], 'offers.jsonl');
    file_put_contents($path, "\n", FILE_APPEND);
    $blocked(fn() => $flow->execute('plan', $id, 'fixture', $sku), 'publication_checksum_mismatch');
    $check($flow->execute('status', $id, 'fixture', $sku)['state'] === 'active', 'Lost receipt on snapshot damage.');
} finally {
    $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
}
$check(!$journal->find($target, $sku), 'The deleted profile left a seller receipt.');
fwrite(STDOUT, "Seller listing lifecycle checks passed: {$checks}\n");
