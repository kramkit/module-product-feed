<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Marketplace\Allocation;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Marketplace\Registry;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Lock\LockManagerInterface;

class Workflow
{
    public function __construct(
        private readonly Connection $connections,
        private readonly Profiles $profiles,
        private readonly LockManagerInterface $locks,
        private readonly Snapshot $snapshot,
        private readonly Providers $providers,
        private readonly Journal $journal,
        private readonly Allocation $allocation
    ) {
    }

    public function dashboard(int $id, string $channel): array
    {
        $result = [];
        foreach ($this->connections->all() as $name => $settings) {
            if (($settings['listing_profile_id'] ?? null) !== $id || $settings['type'] . '_listing' !== $channel) {
                continue;
            }
            $result[$name] = [
                'writes' => self::writable($settings),
                'recent' => $this->journal->recent($id, $settings['fingerprint']),
            ];
        }
        return $result;
    }

    public function execute(string $action, int $id, string $name, string $sku, ?string $confirm = null): array
    {
        return $this->batch($action, $id, $name, [['sku' => $sku, 'confirm' => $confirm]])[0];
    }

    /** Validate the whole selection before a batch begins. Each SKU has an independent durable receipt. */
    public function batch(string $action, int $id, string $name, array $requests): array
    {
        if (!in_array($action, ['plan', 'check', 'advance', 'observe', 'status'], true)
            || !$requests || !array_is_list($requests) || count($requests) > 20) {
            throw new Failure('invalid_listing_request');
        }
        $skus = [];
        foreach ($requests as $request) {
            $sku = $request['sku'] ?? null;
            $confirm = $request['confirm'] ?? null;
            if (!is_array($request) || array_diff_key($request, ['sku' => true, 'confirm' => true])
                || !is_string($sku) || trim($sku) !== $sku || $sku === '' || strlen($sku) > 255
                || preg_match('/\p{C}/u', $sku) !== 0 || in_array($sku, $skus, true)
                || ($action === 'advance' ? !is_string($confirm) || !preg_match('/^[0-9a-f]{64}$/D', $confirm)
                    : $confirm !== null)) {
                throw new Failure('invalid_listing_selection');
            }
            $skus[] = $sku;
        }
        $settings = $this->connections->all()[$name] ?? null;
        if (!$settings || !Registry::supports($settings['type']) || $settings['listing_profile_id'] !== $id) {
            throw new Failure('listing_connection_unavailable');
        }
        if ($action === 'advance' && !self::writable($settings)) {
            throw new Failure('listing_creation_disabled');
        }
        // Share the destination lock with price and inventory updates.
        $lock = 'kramkit_feed_remote_' . substr($settings['fingerprint'], 0, 32);
        if (!$this->locks->lock($lock, 0)) {
            throw new Failure('listing_destination_busy', true);
        }
        try {
            return $this->profiles->locked($id, function (array $profile) use ($settings, $action, $requests, $skus) {
                $target = $settings['fingerprint'];
                $read = in_array($action, ['observe', 'status'], true);
                $rows = $read ? [] : $this->snapshot->read($profile, $settings['type'], $skus);
                $provider = $this->providers->get($settings['type']);
                $work = [];
                foreach ($requests as $request) {
                    $sku = $request['sku'];
                    $prior = $this->journal->find($target, $sku);
                    if ($prior && (int)$prior['profile_id'] !== (int)$profile['id']) {
                        throw new Failure('listing_owned_by_another_profile');
                    }
                    if ($read) {
                        if (!$prior && $action === 'observe') {
                            throw new Failure('listing_operation_missing');
                        }
                        $work[] = ['item' => $prior, 'sku' => $sku];
                        continue;
                    }
                    $job = $this->prepare($provider, $settings, $profile, $rows[$sku], $prior);
                    if ($action === 'advance' && (!$job['allowed']
                        || !hash_equals($job['confirm'], $request['confirm']))) {
                        throw new Failure($job['allowed'] ? 'listing_confirmation_stale' : 'listing_operation_not_ready');
                    }
                    $work[] = $job;
                }
                $results = [];
                $deadline = microtime(true) + 90;
                foreach ($work as $job) {
                    if (microtime(true) >= $deadline) {
                        $results[] = ['sku' => $job['sku'], 'state' => 'skipped', 'code' => 'listing_batch_deadline'];
                        continue;
                    }
                    try {
                        $results[] = match ($action) {
                            'status' => $job['item'] ? self::status($job['item']) : ['state' => 'not_started', 'sku' => $job['sku']],
                            'observe' => $this->observe($provider, $settings, $job['item']),
                            'plan' => self::review($job),
                            'check' => $this->check($provider, $job),
                            'advance' => $this->advance($provider, $profile, $job),
                        };
                    } catch (\Throwable $error) {
                        if (count($work) === 1) {
                            throw $error;
                        }
                        $results[] = ['sku' => $job['sku'], 'state' => 'blocked',
                            'code' => $error instanceof Failure ? $error->reason : 'listing_operation_unavailable'];
                    }
                }
                return $results;
            });
        } finally {
            $this->locks->unlock($lock);
        }
    }

    private function prepare(Provider $provider, array $settings, array $profile, array $row, ?array $prior): array
    {
        $sku = $row['id'];
        $settings = Options::resolve($settings, $profile['definition']['listing_data'] ?? '', $row);
        $plan = $provider->plan($settings, $row);
        $values = Offer::values($row, substr($row['price'], -3));
        if (($plan['sku'] ?? null) !== $sku || ($plan['price'] ?? null) !== $values['price']
            || ($plan['quantity'] ?? null) !== $values['quantity']) {
            throw new Failure('listing_commercial_data_mismatch');
        }
        Options::validate($plan);
        $payload = Options::json(['store' => $profile['definition']['store_id'], 'listing' => $settings['listing'], 'plan' => $plan]);
        if (strlen($payload) > 1048576) {
            throw new Failure('listing_command_too_large');
        }
        $binding = [
            'fingerprint' => $settings['fingerprint'], 'profile_id' => (int)$profile['id'],
            'run_id' => (int)$profile['published_id'], 'sku' => $sku,
            'payload' => $payload, 'plan_hash' => hash('sha256', $payload),
        ];
        $same = $prior && hash_equals($prior['plan_hash'], $binding['plan_hash']);
        $resume = $prior && $prior['state'] === 'action_required' && $same;
        $new = !$prior || (in_array($prior['state'], ['rejected', 'conflict'], true)
            && (!$same || (int)$prior['run_id'] !== $binding['run_id']));
        $allowed = $resume || $new;
        $receipt = $resume ? $prior['receipt'] : [];
        $confirm = hash('sha256', Options::json([
            'v1', $binding['fingerprint'], $settings['name'], $binding['profile_id'], $binding['run_id'],
            $binding['plan_hash'], (int)($prior['sequence'] ?? 0), $receipt,
        ]));
        return compact('settings', 'sku', 'row', 'plan', 'allowed', 'confirm', 'prior', 'receipt', 'binding', 'resume');
    }

    private static function review(array $job): array
    {
        $s = $job['settings'];
        return [
            'sku' => $job['sku'], 'profile_id' => $job['binding']['profile_id'], 'run_id' => $job['binding']['run_id'],
            'state' => $job['allowed'] ? 'planned' : $job['prior']['state'],
            'connection' => $s['name'], 'account' => $s['account'], 'writes_enabled' => self::writable($s),
            'next_action' => !$job['allowed'] ? null : ($job['resume'] ? $job['prior']['code'] : match ($s['type']) {
                'amazon' => 'submit_listing',
                'ebay' => 'create_inventory_item',
                'walmart' => 'submit_item_feed',
                'allegro' => 'create_inactive_offer',
                'kaufland' => 'submit_product_data_or_create_unit',
                default => throw new Failure('unknown_listing_provider'),
            }),
            'command' => $job['plan'], 'receipt' => $job['prior']['receipt'] ?? [],
            'confirm' => $job['allowed'] ? $job['confirm'] : null,
            'code' => $job['allowed'] ? ($job['resume'] ? 'review_next_step' : 'review_new_listing')
                : 'listing_operation_not_ready',
        ];
    }

    private function check(Provider $provider, array $job): array
    {
        if (!$job['allowed'] || $job['resume']) {
            throw new Failure('use_listing_observe');
        }
        $result = $provider->check($job['settings'], $job['plan']);
        if (!in_array($result['state'] ?? '', ['ready', 'conflict', 'rejected', 'pending', 'unconfirmed'], true)) {
            throw new Failure('unexpected_listing_preflight');
        }
        return ['sku' => $job['sku'], 'state' => $result['state'], 'code' => $result['code'],
            'confirm' => $result['state'] === 'ready' ? $job['confirm'] : null, 'receipt' => $result['receipt'] ?? []];
    }

    private function advance(Provider $provider, array $profile, array $job): array
    {
        $settings = $job['settings'];
        $plan = $job['plan'];
        $this->snapshot->assertCurrent($profile, $job['row']);
        // US schema, catalog and restriction checks run before the final SKU lookup in the adapter.
        if (!$job['resume'] && in_array($settings['type'], ['amazon', 'walmart'], true)) {
            $preflight = $this->check($provider, $job);
            if ($preflight['state'] !== 'ready') {
                return $preflight;
            }
        }
        $limit = $this->allocation->forProfile($profile['definition']);
        if (!$limit || $limit($job['sku'], $plan['quantity']) !== $plan['quantity']) {
            throw new Failure('listing_allocation_changed');
        }
        // Commit intent before crossing the network. A crash leaves only the readback path open.
        $item = $this->journal->record($job['binding'], $job['prior'], 'advance', 'submitting',
            'listing_submission_started', $job['receipt']);
        try {
            $result = $provider->advance($settings, $plan, $job['receipt']);
        } catch (\Throwable $error) {
            $certain = $error instanceof Failure && in_array($error->httpStatus, [400, 401, 403, 422], true);
            $result = ['state' => $certain && !$job['resume'] ? 'rejected' : 'unconfirmed',
                'code' => $error instanceof Failure ? $error->reason : 'listing_submission_interrupted',
                'receipt' => $certain && !$job['resume'] ? [] : ['interrupted' => true] + $job['receipt']];
        }
        return $this->finish($item, 'advance', $result);
    }

    private function observe(Provider $provider, array $settings, array $item): array
    {
        $payload = json_decode($item['payload'], true, 32, JSON_THROW_ON_ERROR);
        $settings['listing'] = $payload['listing'];
        if ($item['state'] === 'submitting') {
            $item['receipt']['interrupted'] = true;
        }
        try {
            $result = $provider->observe($settings, $payload['plan'], $item['receipt']);
        } catch (\Throwable $error) {
            $result = ['state' => in_array($item['state'], ['submitting', 'active'], true) ? 'unconfirmed' : $item['state'],
                'code' => $error instanceof Failure ? $error->reason : 'listing_readback_failed',
                'receipt' => $item['receipt'], 'retry_after' => $error instanceof Failure ? $error->retryAfter : 0];
        }
        // A successful handoff remains valid after the update profile changes the original price or stock.
        if ($item['state'] === 'active') {
            return self::status($item) + ['observation' => array_intersect_key($result, ['state' => true, 'code' => true])];
        }
        return $this->finish($item, 'observe', $result);
    }

    private function finish(array $item, string $action, array $result): array
    {
        $state = $result['state'] ?? '';
        $receipt = $result['receipt'] ?? $item['receipt'];
        if ($state === 'active' && $action === 'advance') {
            $state = 'pending';
            $result['code'] = 'listing_requires_independent_readback';
        }
        if ($state === 'ready' || (in_array($state, ['action_required', 'active'], true) && !$receipt)) {
            throw new Failure('unverified_listing_transition');
        }
        $saved = $this->journal->record($item, $item, $action, $state, $result['code'], $receipt,
            (int)($result['retry_after'] ?? 0));
        return self::status($saved);
    }

    private static function status(array $item): array
    {
        return array_intersect_key($item, array_flip(['sku', 'run_id', 'state', 'code', 'receipt', 'sequence',
            'polls', 'next_check', 'updated_at', 'history']));
    }

    private static function writable(array $settings): bool
    {
        return ($settings['allow_writes'] ?? false) === true && ($settings['allow_create'] ?? false) === true;
    }
}
