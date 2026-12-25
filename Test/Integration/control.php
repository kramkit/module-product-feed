<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Optimization\Store;
use KramKit\ProductFeed\Model\Optimization\Workflow;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Publication\Control;
use KramKit\ProductFeed\Model\Publication\Stopped;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Service;
use KramKit\ProductFeed\Model\Remote\Upload;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php') || !isset($argv[2])) {
    exit("Use a disposable Magento root, store ID and color mapping with distinct publishable products.\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$profiles = $om->get(Profiles::class);
$artifacts = $om->get(Artifacts::class);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$control = new class($om->get(ResourceConnection::class)) extends Control {
    public ?array $observed = null;

    public function checkpoint(int $profileId, int $runId, string $phase, int $processed = 0, int $total = 0): void
    {
        parent::checkpoint($profileId, $runId, $phase, $processed, $total);
        if ($this->observed === null && $phase === 'processing' && $processed >= 500) {
            if ($this->stop($profileId, $runId + 1) || $this->stop($profileId + 1, $runId)
                || !$this->stop($profileId, $runId) || !$this->stop($profileId, $runId)) {
                throw new RuntimeException('The stop request did not match the active profile and run exactly.');
            }
            $this->observed = $this->progress($profileId);
        }
    }
};
$runner = $om->get(Runner::class);
$jobs = $om->get(Store::class);
$workflow = $om->get(Workflow::class);
$id = $profiles->save([
    'name' => 'Operator workflow fixture', 'store_id' => (int)$argv[1],
    'channel' => 'google', 'format' => 'xml', 'alerts' => 0, 'condition_confirmed' => 1,
    'mapping' => ['color' => $argv[2], 'brand' => '=Test brand'],
]);
try {
    $authorization = new class implements \Magento\Framework\AuthorizationInterface {
        public function isAllowed($resource, $privilege = null)
        {
            return in_array($resource, ['KramKit_ProductFeed::view', 'KramKit_ProductFeed::manage'], true);
        }
    };
    $api = $om->create(\KramKit\ProductFeed\Api\FeedManagementInterface::class, ['authorization' => $authorization]);
    $check($api->getProfile($id)->getRevision() === 1 && $api->listProfiles(1, 1)->getTotalCount() >= 1,
        'REST service did not return a real profile.');
    $page = $profiles->page(1, 1);
    $check($page['total'] >= 1 && (int)$page['items'][0]['id'] === $id, 'Incorrect profile pagination.');
    $original = $runner->execute($id, 'generate');
    $first = (int)$original['id'];
    $check($original['status'] === 'published' && $artifacts->intact($original), 'Expected an intact initial publication.');
    $testRunner = $om->create(Runner::class, ['control' => $control]);
    $cancelled = $testRunner->execute($id, 'generate');
    $run = (int)$cancelled['id'];
    $check($cancelled['status'] === 'stopped', 'Stop failed. Use a catalog of at least 500 products.');
    $check(($control->observed['stop_requested'] ?? false) && $control->observed['processed'] === 500
        && $control->observed['run_id'] === $run && $control->observed['total'] >= 500, 'Progress mismatch.');
    $check(!$control->stop($id, $run) && $control->progress($id) === null, 'Stale run accepted a stop.');
    $check(!glob(dirname($artifacts->path($run, 'report.csv')) . '/' . $run . '-*'), 'Partial files were left behind.');
    $profiles->locked($id, function (array $profile) use ($profiles, $id, $control, $check): void {
        [$last] = $profiles->begin($profile, 'generate');
        $check($control->stop($id, $last), 'Final stop was not recorded.');
        try {
            $profiles->finish($id, $last, 'published', []);
            throw new RuntimeException('Publication ignored a stop made immediately before commit.');
        } catch (Stopped) {
            $profiles->finish($id, $last, 'stopped', []);
        }
    });
    $check((int)$profiles->get($id)['published_id'] === $first && $artifacts->intact($original), 'Old publication lost.');
    $check(count($profiles->history($id, 2)) === 2, 'Run history ignored the limit.');
    $pilot = $om->get(Pilot::class)->run($id);
    $check($pilot['status'] === 'ready', 'Expected verified publication. ' . json_encode($pilot['blockers']));
    $target = ['profile_id' => $id, 'enabled' => true, 'type' => 'https'];
    $connection = new Connection(new DeploymentConfig($om->get(DeploymentConfig\Reader::class), [
        'kramkit_feed_remote' => [
            'manual-fixture' => $target + ['url' => 'https://example.org/manual'],
            'auto-fixture' => $target + ['url' => 'https://example.org/auto', 'automatic' => true],
        ],
    ]));
    $upload = new class extends Upload {
        public array $sent = [];
        public function __construct()
        {
        }
        public function send(array $connection, $stream, int $run, string $format): void
        {
            $this->sent[] = [$run, $format, hash('sha256', stream_get_contents($stream))];
        }
    };
    $service = $om->create(Service::class, ['settings' => $connection, 'upload' => $upload]);
    foreach ([['manual-fixture', 1, $first], ['auto-fixture', 2, $first], ['auto-fixture', 1, $run]] as [$name, $rev, $pub]) {
        try {
            $service->syncApproved($id, $name, $rev, $pub);
            throw new RuntimeException('Unapproved delivery accepted.');
        } catch (Failure $failure) {
            $check($failure->reason === 'delivery_approval_changed' && !$upload->sent, 'Unexpected delivery.');
        }
    }
    $service->syncApproved($id, 'auto-fixture', 1, $first);
    $service->syncApproved($id, 'auto-fixture', 1, $first);
    $check($upload->sent === [[$first, 'xml', $original['summary']['feed_hash']]], 'Expected one exact upload.');
    $check($api->verify($id)->getStatus() === 'ready', 'REST verification did not use the actual Pilot.');
    $job = $workflow->enqueue($id, 'local-title', 115, false)['job_id'];
    $check($workflow->enqueue($id, 'local-title', 115, false)['existing'] && $jobs->recent($id) === [$job], 'Duplicate job.');
    $workflow->work($job);
    $workflow->work($job);
    $status = $workflow->status($job);
    $check($status['state'] === 'ready' && $status['scanned'] === 115 && $status['suggestions']['pending'] >= 4,
        'Expected local suggestions in two batches. ' . json_encode($status));
    $rows = $jobs->page($job, 0, 2);
    $more = $jobs->page($job, (int)$rows[1]['id'], 2);
    $check(count($rows) === 2 && $more[0]['id'] > $rows[1]['id'], 'Duplicate review page.');
    $workflow->decide($job, [$rows[1]['sku']], false);
    $workflow->decide($job, [$rows[0]['sku']], true);
    $workflow->decide($job, [$more[0]['sku']], true);
    $copy = $profiles->get($id)['definition'];
    $check(count(Supplement::approvedCopyRows($copy)) === 2, 'Missing approved rows.');
    $check($workflow->status($job)['suggestions']['rejected'] === 1, 'Rejection was lost.');
    $check(!isset($profiles->page(1, 1)['items'][0]['definition']['supplement_copy_data']), 'Private rows in list.');
    $redacted = $api->getProfile($id)->getDefinitionJson();
    $check(!str_contains($redacted, 'supplement_copy_data'), 'REST returned private content rows.');
    unset($copy['supplement_copy_data']);
    $api->update($id, 3, $redacted);
    $check(count(Supplement::approvedCopyRows($profiles->get($id)['definition'])) === 2, 'Hidden copy was lost.');
    try {
        $workflow->decide($job, [$more[1]['sku']], true);
        throw new RuntimeException('Old job was accepted on a changed profile.');
    } catch (LocalizedException) {
        $check(!$workflow->status($job)['current_source'], 'Unrelated revision did not invalidate review.');
    }
    $profiles->restore($id, 4, 1);
    $check(!Supplement::approvedCopyRows($profiles->get($id)['definition']), 'Revision restore retained a newer overlay.');
    $check($runner->execute($id, 'generate')['status'] === 'published', 'New run failed after stop.');
} finally {
    $profiles->task($id, (int)$profiles->get($id)['revision'], 'delete');
}
$check(!$jobs->recent($id) && !$jobs->page($job, 0), 'Review records were not removed with the profile.');
echo "Feed operator workflow passed $checks checks.\n";
