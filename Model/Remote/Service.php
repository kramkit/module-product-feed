<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Listing\References;
use KramKit\ProductFeed\Model\Marketplace\Registry;
use KramKit\ProductFeed\Model\Marketplace\Sync;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Service
{
    public function __construct(
        private readonly Connection $settings,
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly LockManagerInterface $locks,
        private readonly Ledger $ledger,
        private readonly Payload $payload,
        private readonly Google $google,
        private readonly Meta $meta,
        private readonly Upload $upload,
        private readonly ?Sync $market = null,
        private readonly ?\KramKit\ProductFeed\Model\Diagnostics\Pilot $pilot = null,
        private readonly ?\KramKit\ProductFeed\Model\Notification\Email $email = null
    ) {
    }

    public function connections(int $id): array
    {
        $result = [];
        foreach ($this->settings->all() as $settings) {
            if ($settings['profile_id'] === $id) {
                $result[] = $this->publicSettings($settings);
            }
        }
        return $result;
    }

    public function automatic(): array
    {
        return array_values(array_map($this->publicSettings(...), array_filter(
            $this->settings->all(),
            static fn(array $settings): bool => $settings['automatic']
        )));
    }

    public function status(int $id, string $name, ?string $sku = null): array
    {
        $settings = $this->connection($id, $name);
        $remote = $this->ledger->connection($settings);
        $view = $this->publicSettings($settings);
        if ($remote === null) {
            return $view + ['state' => 'ready', 'counts' => [], 'errors' => [], 'item' => null];
        }
        $run = (int)$remote['staged_run_id'];
        $remoteId = (int)$remote['id'];
        $item = $sku !== null ? $this->ledger->item($remoteId, $sku) : null;
        return $view + [
            'state' => $remote['state'],
            'staged_run_id' => $run ?: null,
            'uploaded_run_id' => $remote['uploaded_run_id'] ? (int)$remote['uploaded_run_id'] : null,
            'updated_at' => $remote['updated_at'],
            'error_code' => $remote['error_code'],
            'retry_at' => $remote['retry_at'],
            'counts' => $sku === null ? $this->ledger->counts($remoteId, $run) : [],
            'errors' => $sku === null ? $this->ledger->errors($remoteId, $run) : [],
            'item' => $item === null ? null : [
                'sku' => $item['sku'],
                'run_id' => (int)$item['run_id'],
                'in_snapshot' => (int)$item['run_id'] === $run,
                'state' => $item['state'],
                'error_code' => $item['error_code'],
                'attempts' => (int)$item['attempts'],
                'retry_at' => $item['retry_at'],
                'applied_at' => $item['applied_at'],
                'observed_at' => $item['observed_at'],
                'observation' => $item['observation'] === null
                    ? null : json_decode($item['observation'], true, 16, JSON_THROW_ON_ERROR),
            ],
        ];
    }

    /** Verify every byte of an approved snapshot before displaying or comparing one exact SKU. */
    public function inspect(int $id, string $name, string $sku, bool $live): array
    {
        $settings = $this->connection($id, $name);
        if ($sku === '' || !$this->api($settings['type'])) {
            throw new LocalizedException(__('Choose a catalog API and supply one exact SKU.'));
        }
        [$run, $stream, , $hash] = $this->snapshot($settings, 0);
        $plan = null;
        try {
            foreach ($this->rows($settings, $stream, $hash) as $key => $data) {
                if ((string)$key === $sku) {
                    if ($plan !== null) {
                        throw new Failure('duplicate_offer_id');
                    }
                    $plan = json_decode($data, true, 32, JSON_THROW_ON_ERROR);
                }
            }
        } finally {
            fclose($stream);
        }
        if (!$plan || !$this->stillPublished($settings, $run)) {
            throw new Failure('published_offer_unavailable');
        }
        $report = $this->publicSettings($settings) + [
            'run_id' => $run, 'sku' => $sku, 'snapshot_sha256' => $hash,
            'command_sha256' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
        ];
        if (!$live) {
            return $report + ['state' => 'planned', 'command' => $plan];
        }
        $seen = match ($settings['type']) {
            'google' => $this->google->observe($settings, $sku, $plan),
            'meta' => $this->meta->observe($settings, $sku, $plan),
            default => $this->market->read($settings, $plan),
        };
        $rejected = array_sum(array_column($seen['destinations'] ?? [], 'disapproved'));
        $rejected += (int)in_array(strtolower((string)($seen['review_status'] ?? '')),
            ['rejected', 'disapproved', 'blocked'], true);
        $decision = match (true) {
            $rejected > 0 => 'rejected',
            $settings['type'] === 'google' => match (true) {
                !empty($seen['truncated']) => 'unknown',
                array_sum(array_column($seen['destinations'] ?? [], 'pending')) > 0 => 'pending',
                array_sum(array_column($seen['destinations'] ?? [], 'approved')) > 0 => 'approved',
                default => 'unknown',
            },
            $settings['type'] === 'meta' => match (strtolower((string)($seen['review_status'] ?? ''))) {
                'approved' => 'approved', 'pending', 'pending_review' => 'pending', default => 'unknown',
            },
            default => 'existing_listing',
        };
        $state = ($seen['result'] ?? '') !== 'matches' || $rejected ? 'different'
            : (in_array($decision, ['pending', 'unknown'], true) ? 'review_unconfirmed' : 'matched');
        return $report + ['state' => $state, 'decision' => $decision,
            'observation' => $seen, 'checked_at' => Ledger::now()];
    }

    public function syncApproved(int $id, string $name, int $revision, int $runId): array
    {
        return $this->sync($id, $name, approval: [$revision, $runId]);
    }

    public function sync(
        int $id,
        string $name,
        string $action = 'sync',
        ?string $sku = null,
        int $seconds = 35,
        bool $report = true,
        ?array $approval = null
    ): array
    {
        if (!in_array($action, ['sync', 'baseline', 'retry'], true)) {
            throw new LocalizedException(__('Unknown synchronization operation.'));
        }
        $this->locked($id, $name, function (array $connection, array $state) use ($action, $sku, $seconds): void {
            $remote = (int)$state['id'];
            $profile = $this->profiles->get($connection['profile_id']);
            $api = $this->api($connection['type']);
            $current = (int)$profile['published_id'];
            if ($current < 1) {
                $this->ledger->update($remote, ['state' => 'waiting_for_feed', 'error_code' => null]);
                return;
            }
            $lastRun = max((int)$state['staged_run_id'], (int)$state['uploaded_run_id']);
            if ($current < $lastRun && $action !== 'baseline') {
                $this->ledger->update($remote, ['state' => 'rollback_hold', 'error_code' => 'older_publication']);
                return;
            }
            $runId = $current;
            $isMarket = Registry::supports($connection['type']);
            $deadline = microtime(true) + $seconds;
            if ($isMarket) {
                if (!$this->market || ($connection['allow_writes'] ?? false) !== true) {
                    throw new Failure('marketplace_writes_disabled', false, true);
                }
                $publication = $this->profiles->run($runId);
                References::verify($connection, $profile, $publication);
                if ((int)$publication['revision'] !== (int)$profile['revision']
                    || ($publication['summary']['full_at'] ?? 0) < time() - 86400) {
                    throw new Failure('marketplace_publication_stale', false, true);
                }
                if (!$this->artifacts->intact($publication)) {
                    throw new Failure('marketplace_checksum_mismatch', false, true);
                }
                if (!in_array($action, ['retry', 'baseline'], true)
                    && ($state['state'] === 'failed' || ($state['retry_at'] ?? '') > Ledger::now())
                ) {
                    return;
                }
                try {
                    $clear = $this->market->drain($connection, $remote, $deadline, $sku);
                    if (!$clear && $runId !== (int)$state['staged_run_id']) {
                        $this->ledger->update($remote, ['state' => 'waiting_for_readback', 'error_code' => 'previous_operations_pending']);
                        return;
                    }
                } catch (Failure $failure) {
                    $this->defer($remote, $state, $failure, $profile, $runId);
                    return;
                }
            } elseif ($sku !== null && !$api) {
                throw new LocalizedException(__('Single-SKU sync requires a catalog API connection.'));
            }
            if ($api && $runId !== (int)$state['staged_run_id']) {
                try {
                    [$runId, $stream, , $hash] = $this->snapshot($connection, $action === 'baseline' ? 0 : $lastRun);
                } catch (Failure $failure) {
                    $this->ledger->update($remote, ['state' => 'invalid_feed', 'error_code' => $failure->reason]);
                    return;
                }
                try {
                    $this->ledger->stage($remote, $runId, $this->rows($connection, $stream, $hash));
                } catch (Failure $failure) {
                    $this->ledger->update($remote, ['state' => 'invalid_feed', 'error_code' => $failure->reason]);
                    return;
                } finally {
                    fclose($stream);
                }
            }
            if ($api && $sku !== null) {
                $target = $this->ledger->item($remote, $sku);
                if (!$target || (int)$target['run_id'] !== $runId) {
                    throw new Failure('published_offer_unavailable');
                }
            }
            if ($action === 'baseline' || $action === 'retry') {
                if ($api) {
                    $this->ledger->reset($remote, $runId, $action === 'baseline', $sku, $isMarket);
                }
                $this->ledger->update($remote, ['state' => 'ready', 'error_code' => null, 'attempts' => 0, 'retry_at' => null]);
                $state['state'] = 'ready';
                $state['attempts'] = 0;
                $state['retry_at'] = null;
            }
            if ($state['state'] === 'failed' || $state['retry_at'] !== null && $state['retry_at'] > Ledger::now()) {
                return;
            }
            try {
                if ($api) {
                    if (!$this->stillPublished($connection, $runId)) {
                        return;
                    }
                    if ($isMarket) {
                        $this->market->submit($connection, $remote, $runId, $deadline, $sku,
                            fn(): bool => $this->stillPublished($connection, $runId), $profile['definition']);
                    } else {
                        $this->push($connection, $remote, $runId, microtime(true) + $seconds, $sku);
                    }
                } elseif ($action === 'baseline' || (int)$state['uploaded_run_id'] !== $runId) {
                    [$runId, $stream, $format, $hash] = $this->snapshot($connection, $action === 'baseline' ? 0 : $lastRun);
                    try {
                        $checksum = hash_init('sha256');
                        hash_update_stream($checksum, $stream);
                        if (!feof($stream) || !rewind($stream)
                            || !hash_equals($hash, hash_final($checksum))
                        ) {
                            throw new Failure('feed_checksum_mismatch', false, true);
                        }
                        if (!$this->stillPublished($connection, $runId)) {
                            return;
                        }
                        $this->upload->send($connection, $stream, $runId, $format);
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                    $this->ledger->update($remote, ['uploaded_run_id' => $runId]);
                    $this->email?->delivery($profile, $runId, $remote, true);
                }
                if ($state['state'] !== 'ready' || $state['attempts']) {
                    $this->ledger->update($remote, ['state' => 'ready', 'error_code' => null, 'attempts' => 0, 'retry_at' => null]);
                }
            } catch (Failure $failure) {
                $this->defer($remote, $state, $failure, $profile, $runId);
            }
        }, $approval);
        return $report ? $this->status($id, $name, $sku) : [];
    }

    private function defer(int $remote, array $state, Failure $failure, array $profile, int $runId): void
    {
        $attempt = (int)$state['attempts'] + 1;
        $retry = $failure->nextAttempt($attempt);
        $this->ledger->update($remote, [
            'state' => $retry === null ? 'failed' : 'retry', 'error_code' => $failure->reason,
            'attempts' => $attempt, 'retry_at' => $retry,
        ]);
        if ($retry === null) {
            $this->email?->delivery($profile, $runId, $remote, false);
        }
    }

    public function reconcile(int $id, string $name, string $sku): array
    {
        $this->locked($id, $name, function (array $connection, array $state) use ($sku): void {
            $remote = (int)$state['id'];
            $item = $this->ledger->item($remote, $sku);
            if ($item && Registry::supports($connection['type'])) {
                $this->market->confirm($connection, $remote, $item);
                return;
            }
            if (!$item || !in_array($connection['type'], ['google', 'meta'], true)) {
                throw new LocalizedException(__('Select a SKU recorded for this catalog connection.'));
            }
            if ($item['handle'] !== null) {
                $this->poll($connection, $remote, (int)$state['staged_run_id'], $item['handle']);
                $item = $this->ledger->item($remote, $sku);
            }
            $this->observe($connection, $remote, $item);
        });
        return $this->status($id, $name, $sku);
    }

    public function delete(int $id, string $name, string $sku, string $confirmation): array
    {
        if ($sku === '' || !hash_equals($sku, $confirmation)) {
            throw new LocalizedException(__('Repeat the exact SKU with --confirm-sku to delete it remotely.'));
        }
        $this->locked($id, $name, function (array $connection, array $state) use ($id, $sku): void {
            $this->profiles->locked($id, function (array $profile) use ($connection, $state, $sku): void {
                $remote = (int)$state['id'];
                $item = $this->ledger->item($remote, $sku);
                if (!in_array($connection['type'], ['google', 'meta'], true)
                    || !$profile['published_id'] || (int)$profile['published_id'] !== (int)$state['staged_run_id']
                    || !$item || (int)$item['run_id'] === (int)$profile['published_id']
                    || $item['applied_hash'] === null || $item['handle'] !== null || $item['state'] === 'deleted'
                ) {
                    throw new LocalizedException(__('Delete requires a previously synchronized SKU absent from the staged current feed and with no pending operation.'));
                }
                if ($connection['type'] === 'google') {
                    $this->google->remove($connection, $sku);
                    $this->ledger->change($remote, $sku, $this->deleted());
                    return;
                }
                $result = $this->meta->send($connection, [['method' => 'DELETE', 'data' => ['id' => $sku]]]);
                if (isset($result['errors'][$sku]) || $result['handle'] === null) {
                    throw new Failure($result['errors'][$sku] ?? 'meta_delete_not_queued');
                }
                $this->ledger->change($remote, $sku, [
                    'state' => 'deleting', 'error_code' => null, 'handle' => $result['handle'],
                    'submitted_hash' => null, 'attempts' => 0, 'retry_at' => null,
                ]);
            });
        });
        return $this->status($id, $name, $sku);
    }

    public function insights(int $id, string $name, string $from, string $to): array
    {
        $connection = $this->connection($id, $name);
        if ($connection['type'] !== 'google') {
            throw new LocalizedException(__('Performance reports require a Google Merchant connection.'));
        }
        return $this->google->insights($connection, $from, $to);
    }

    private function push(array $connection, int $remote, int $run, float $deadline, ?string $only): void
    {
        $google = $connection['type'] === 'google';
        if (!$google && $only !== null) {
            $selected = $this->ledger->item($remote, $only);
            if ($selected && $selected['handle'] !== null) {
                $this->poll($connection, $remote, $run, $selected['handle']);
            }
        } elseif (!$google) {
            foreach ($this->ledger->pending($remote, 3) as $handle) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                $this->poll($connection, $remote, $run, $handle);
            }
        }
        if (microtime(true) >= $deadline) {
            return;
        }
        $work = $this->ledger->work($remote, $run, $google, $google ? 40 : 100, $only);
        if ($google) {
            foreach ($work as $item) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                $sku = $item['sku'];
                try {
                    $this->google->send($connection, $sku, $this->decode($item));
                    $this->ledger->change($remote, $sku, $this->applied($item['desired_hash']));
                } catch (Failure $failure) {
                    if ($failure->connectionWide || $failure->httpStatus === 404) {
                        throw $failure;
                    }
                    $this->ledger->change($remote, $sku, $this->rejected($item, $failure));
                }
            }
        } elseif ($work) {
            $this->batch($connection, $remote, $work);
        } elseif ($only !== null) {
            $single = $this->ledger->item($remote, $only);
            if ($single && $single['state'] === 'isolate' && $single['handle'] === null) {
                $this->batch($connection, $remote, [$single]);
            }
        } else {
            foreach ($this->ledger->isolated($remote, $run, 4) as $item) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                $this->batch($connection, $remote, [$item]);
            }
        }
        if ($only !== null) {
            return;
        }
        foreach ($this->ledger->nextObservation($remote, $run, $google ? 6 : 3) as $item) {
            if (microtime(true) >= $deadline) {
                return;
            }
            // A reporting permission or status API failure must not stop catalog writes.
            try {
                $seen = $this->observe($connection, $remote, $item);
                if ($google && ($connection['repair_rejections'] ?? false) === true
                    && Google::repairable($seen, $connection['repair_issue_codes'] ?? []) && microtime(true) < $deadline) {
                    $this->restoreRejected($connection, $remote, $item);
                }
            } catch (Failure $failure) {
                $this->saveObservation($remote, $item['sku'], ['result' => 'lookup_failed', 'code' => $failure->reason]);
                break;
            }
        }
    }

    private function batch(array $connection, int $remote, array $items): void
    {
        $requests = array_map(fn(array $item): array => ['method' => 'UPDATE', 'data' => $this->decode($item)], $items);
        try {
            $result = $this->meta->send($connection, $requests);
        } catch (Failure $failure) {
            if ($failure->connectionWide || count($items) === 1) {
                if ($failure->connectionWide) {
                    throw $failure;
                }
                $this->ledger->change($remote, $items[0]['sku'], $this->rejected($items[0], $failure));
                return;
            }
            // Graph can reject an entire request for one invalid item. Isolate the row in later ticks.
            $this->ledger->changeItems($remote, $items, static fn(): array => ['state' => 'isolate', 'error_code' => $failure->reason]);
            return;
        }
        $this->ledger->changeItems($remote, $items, function (array $item) use ($result): array {
            $error = $result['errors'][$item['sku']] ?? null;
            if ($error !== null) {
                return $this->rejected($item, new Failure($error));
            }
            return [
                'state' => 'pending', 'handle' => $result['handle'], 'submitted_hash' => $item['desired_hash'],
                'error_code' => null, 'retry_at' => gmdate('Y-m-d H:i:s', time() + 30),
            ];
        });
    }

    private function poll(array $connection, int $remote, int $run, string $handle): void
    {
        $items = $this->ledger->batch($remote, $handle);
        if (!$items) {
            return;
        }
        try {
            $result = $this->meta->poll($connection, $handle);
        } catch (Failure $failure) {
            $this->ledger->changeItems($remote, $items, static function (array $item) use ($failure): array {
                $attempts = (int)$item['attempts'] + 1;
                $retry = $failure->nextAttempt($attempts);
                return [
                    'state' => $retry === null ? 'unconfirmed' : $item['state'], 'retry_at' => $retry,
                    'attempts' => $attempts, 'error_code' => $failure->reason,
                ];
            });
            if ($failure->connectionWide) {
                throw $failure;
            }
            return;
        }
        if ($result['state'] === 'pending') {
            $this->ledger->changeItems($remote, $items, static function (array $item): array {
                $attempts = (int)$item['attempts'] + 1;
                return [
                    'state' => $attempts >= 30 ? 'unconfirmed' : ($item['submitted_hash'] === null ? 'deleting' : 'pending'),
                    'attempts' => $attempts, 'error_code' => $attempts >= 30 ? 'meta_pending_timeout' : null,
                    'retry_at' => gmdate('Y-m-d H:i:s', time() + 60),
                ];
            });
            return;
        }
        $clear = ['handle' => null, 'submitted_hash' => null, 'retry_at' => null];
        $this->ledger->changeItems($remote, $items, function (array $item) use ($result, $clear, $run): array {
            $sku = $item['sku'];
            $failed = $result['errors'][$sku] ?? ($result['state'] === 'failed' ? 'meta_batch_failed' : null);
            if ($failed === null && $result['unattributed_errors']) {
                $failed = 'meta_unattributed_error';
            }
            $submitted = $item['submitted_hash'];
            if ($failed !== null) {
                if ($submitted !== null && $submitted !== $item['desired_hash']) {
                    return ['state' => 'urgent', 'error_code' => null, 'attempts' => 0] + $clear;
                }
                return $this->rejected($item, new Failure($failed)) + $clear;
            }
            if ($submitted === null) {
                $deleted = $this->deleted();
                if ((int)$item['run_id'] === $run) {
                    $deleted['state'] = 'urgent';
                }
                return $deleted + $clear;
            }
            $applied = $this->applied($submitted);
            if ($submitted !== $item['desired_hash']) {
                $applied['state'] = 'urgent';
            }
            $applied['error_code'] = $result['warnings'][$sku] ?? null;
            return $applied + $clear;
        });
    }

    private function observe(array $connection, int $remote, array $item): array
    {
        $client = $connection['type'] === 'google' ? $this->google : $this->meta;
        $seen = $client->observe($connection, $item['sku'], $this->decode($item));
        $this->saveObservation($remote, $item['sku'], $seen);
        return $seen;
    }

    /** A single Google replay can restore a divergent price or stock value from a recent approved snapshot. */
    private function restoreRejected(array $connection, int $remote, array $item): void
    {
        if ($item['desired_hash'] === $item['submitted_hash'] || $item['desired_hash'] !== $item['applied_hash']
            || !hash_equals($item['desired_hash'], hash('sha256', $item['payload']))) {
            return;
        }
        $profile = $this->profiles->get($connection['profile_id']);
        if (empty($profile['definition']['repair_enabled']) || (int)$profile['published_id'] !== (int)$item['run_id']) {
            return;
        }
        $run = $this->profiles->run((int)$item['run_id']);
        if ((int)$profile['revision'] !== (int)$run['revision'] || ($run['summary']['full_at'] ?? 0) < time() - 86400
            || !$this->artifacts->intact($run) || !$this->stillPublished($connection, (int)$run['id'])) {
            return;
        }
        // Reserve the one replay before the request. Never loop on a lost response or a policy rejection.
        $sku = $item['sku'];
        $this->ledger->change($remote, $sku, ['submitted_hash' => $item['desired_hash'], 'error_code' => 'repair_unconfirmed']);
        try {
            $this->google->send($connection, $sku, $this->decode($item));
            $this->ledger->change($remote, $sku, [
                'applied_at' => Ledger::now(), 'observed_at' => null, 'error_code' => null,
                'observation' => json_encode(['result' => 'repair_submitted'], JSON_THROW_ON_ERROR),
            ]);
        } catch (Failure $error) {
            $this->ledger->change($remote, $sku, ['error_code' => $error->reason]);
            if ($error->connectionWide) {
                throw $error;
            }
        }
    }

    private function saveObservation(int $remote, string $sku, array $result): void
    {
        $this->ledger->change($remote, $sku, [
            'observed_at' => Ledger::now(), 'observation' => json_encode($result, JSON_THROW_ON_ERROR),
        ]);
    }

    private function applied(string $hash): array
    {
        return [
            'state' => 'applied', 'applied_hash' => $hash, 'applied_at' => Ledger::now(), 'error_code' => null,
            'attempts' => 0, 'retry_at' => null, 'observed_at' => null, 'observation' => null,
        ];
    }

    private function deleted(): array
    {
        return [
            'state' => 'deleted', 'applied_hash' => null, 'applied_at' => null, 'error_code' => null,
            'attempts' => 0, 'retry_at' => null, 'observed_at' => null, 'observation' => null,
        ];
    }

    private function rejected(array $item, Failure $failure): array
    {
        $attempts = (int)$item['attempts'] + 1;
        $retry = $failure->nextAttempt($attempts);
        return [
            'state' => $retry === null ? 'failed' : 'retry', 'error_code' => $failure->reason,
            'attempts' => $attempts, 'retry_at' => $retry,
        ];
    }

    private function snapshot(array $connection, int $minimum): array
    {
        $read = function (array $profile) use ($connection, $minimum): array {
            $runId = (int)$profile['published_id'];
            $api = $this->api($connection['type']);
            if (!$runId || $api && !$this->matchingChannel($connection['type'], $profile['definition']['channel'])) {
                throw new Failure('publication_unavailable', true, true);
            }
            if ($runId < $minimum) {
                throw new Failure('older_publication', false, true);
            }
            $run = $this->profiles->run($runId);
            if ((int)$run['profile_id'] !== (int)$profile['id'] || $run['status'] !== 'published'
                || !isset(Presets::formats()[$run['summary']['format'] ?? ''])
            ) {
                throw new Failure('publication_unavailable', true, true);
            }
            References::verify($connection, $profile, $run);
            $hash = $run['summary'][$api ? 'offers_hash' : 'feed_hash'] ?? '';
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new Failure('publication_checksum_unavailable', false, true);
            }
            try {
                $file = $api ? $this->artifacts->path($runId, 'offers.jsonl') : $this->artifacts->download($run, 'feed');
            } catch (LocalizedException) {
                throw new Failure('feed_artifact_unavailable', true, true);
            }
            $stream = is_readable($file) ? @fopen($file, 'rb') : false;
            if (!$stream) {
                throw new Failure($api ? 'offer_snapshot_unavailable' : 'feed_artifact_unavailable', true, true);
            }
            return [$runId, $stream, $run['summary']['format'], $hash];
        };
        $id = $connection['profile_id'];
        return !empty($connection['_profile_locked']) ? $read($this->profiles->get($id)) : $this->profiles->locked($id, $read);
    }

    private function rows(array $connection, $stream, string $hash): \Generator
    {
        $checksum = hash_init('sha256');
        while (($line = fgets($stream, 65537)) !== false) {
            try {
                hash_update($checksum, $line);
                $offer = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($offer) || strlen($line) > 65535) {
                    throw new Failure('invalid_offer_snapshot', false, true);
                }
                $type = $connection['type'];
                $payload = Registry::supports($type)
                    ? $this->market->plan($connection, $offer)
                    : $this->payload->build($type, $offer);
                yield $offer['id'] => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException) {
                throw new Failure('invalid_offer_snapshot', false, true);
            }
        }
        if (!feof($stream)) {
            throw new Failure('offer_snapshot_read_failed', true, true);
        }
        if (!hash_equals($hash, hash_final($checksum))) {
            throw new Failure('offer_snapshot_checksum_mismatch', false, true);
        }
    }

    private function decode(array $item): array
    {
        return json_decode($item['payload'], true, 16, JSON_THROW_ON_ERROR);
    }

    private function locked(int $id, string $name, callable $work, ?array $approval = null): void
    {
        $connection = $this->connection($id, $name);
        $key = 'kramkit_feed_remote_' . substr($connection['fingerprint'], 0, 32);
        if (!$this->locks->lock($key, 0)) {
            throw new LocalizedException(__('This remote connection is busy.'));
        }
        try {
            $profile = $this->profiles->get($id);
            if ($this->api($connection['type'])
                && !$this->matchingChannel($connection['type'], $profile['definition']['channel'])
            ) {
                throw new LocalizedException(__('The remote connection must match the profile channel.'));
            }
            unset($connection['_profile_locked']);
            if ($approval === null) {
                $work($connection, $this->ledger->connection($connection, true));
                return;
            }
            // Hold the destination and profile locks through staging and delivery of the exact approved run.
            $this->profiles->locked($id, function (array $profile) use ($id, $approval, $connection, $work): void {
                if (!$connection['automatic'] || !$this->pilot || (int)$profile['revision'] !== $approval[0]
                    || (int)$profile['published_id'] !== $approval[1] || $this->pilot->run($id)['status'] !== 'ready') {
                    throw new Failure('delivery_approval_changed');
                }
                $work(['_profile_locked' => true] + $connection, $this->ledger->connection($connection, true));
            });
        } finally {
            $this->locks->unlock($key);
        }
    }

    private function connection(int $id, string $name): array
    {
        $connection = $this->settings->all()[$name] ?? null;
        if (!$connection || $connection['profile_id'] !== $id) {
            throw new LocalizedException(__('The remote connection is disabled or does not belong to this profile.'));
        }
        unset($connection['_profile_locked']);
        return $connection;
    }

    private function api(string $type): bool
    {
        return in_array($type, ['google', 'meta'], true) || Registry::supports($type);
    }

    private function matchingChannel(string $type, string $channel): bool
    {
        if (Registry::supports($type)) {
            return $channel === $type . '_sync';
        }
        $preset = Presets::all()[$channel] ?? [];
        if (isset($preset['base'])) {
            $channel = $preset['base'];
        }
        return in_array($channel, match ($type) {
            'google' => ['google', 'google_apparel', 'google_unit_pricing', 'google_certification'],
            'meta' => ['meta', 'meta_apparel'],
            default => [],
        }, true);
    }

    private function stillPublished(array $connection, int $run): bool
    {
        $profile = $this->profiles->get($connection['profile_id']);
        return (int)$profile['published_id'] === $run && (!Registry::supports($connection['type'])
            || (int)$this->profiles->run($run)['revision'] === (int)$profile['revision']);
    }

    private function publicSettings(array $settings): array
    {
        return [
            'profile_id' => $settings['profile_id'],
            'name' => $settings['name'],
            'type' => $settings['type'],
            'automatic' => $settings['automatic'],
            'writes_enabled' => !Registry::supports($settings['type']) || ($settings['allow_writes'] ?? false) === true,
        ];
    }
}
