<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\GoogleInventory;

use JsonException;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Lock\LockManagerInterface;

class Inventory
{
    private const MAX_RECORD_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly Pilot $pilot,
        private readonly Connection $connections,
        private readonly LockManagerInterface $locks,
        private readonly Client $client
    ) {
    }

    public function run(
        int $id,
        string $connectionName,
        string $sku,
        string $location,
        string $mode = 'plan',
        ?int $confirmedRun = null,
        ?string $confirmedSku = null,
        ?string $confirmedPlan = null
    ): array {
        if ($id < 1 || !in_array($mode, ['plan', 'apply', 'verify'], true)
            || !preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/', $connectionName)
            || !preg_match('/\A[^\p{C}\s][^\p{C}]{0,49}\z/u', $sku) || trim($sku) !== $sku
            || !preg_match('/\A[a-zA-Z0-9]{1,100}\z/', $location)
        ) {
            throw new Failure('invalid_inventory_scope');
        }
        if ($mode !== 'plan' && ($confirmedRun === null || $confirmedRun < 1)
            || $mode === 'apply' && ($confirmedSku !== $sku || $confirmedPlan === null
                || !preg_match('/\A[a-f0-9]{64}\z/', $confirmedPlan))
        ) {
            throw new Failure('inventory_confirmation_required');
        }
        $connection = $this->connections->all()[$connectionName] ?? null;
        $locations = $connection['inventory_writes'][$id] ?? null;
        if (($connection['type'] ?? null) !== 'google' || !is_array($locations) || !array_is_list($locations)
            || !in_array($location, $locations, true)
        ) {
            throw new Failure('inventory_connection_not_enabled');
        }

        $key = $mode === 'plan' ? null : 'kramkit_feed_remote_' . substr($connection['fingerprint'], 0, 32);
        if ($key !== null && !$this->locks->lock($key, 0)) {
            throw new Failure('inventory_connection_busy');
        }
        try {
            return $this->profiles->locked($id, function (array $profile) use (
                $id, $connection, $sku, $location, $mode, $confirmedRun, $confirmedPlan
            ): array {
                $plan = $this->plan($id, $profile, $connection, $sku, $location, $confirmedRun);
                if ($mode === 'plan') {
                    return ['status' => 'planned', 'submitted' => false] + $plan;
                }
                if ($mode === 'apply' && !hash_equals($plan['approval_sha256'], $confirmedPlan)) {
                    throw new Failure('inventory_plan_changed');
                }
                return $this->client->run($connection, $sku, $plan['kind'], $location, $plan['attributes'], $mode === 'apply')
                    + $plan;
            });
        } finally {
            if ($key !== null) {
                $this->locks->unlock($key);
            }
        }
    }

    private function plan(int $id, array $profile, array $connection, string $sku, string $location, ?int $confirmedRun): array
    {
        $definition = $profile['definition'];
        [$kind, $locationField, $maxLength] = match ($definition['channel']) {
            'google_local_inventory' => ['local', 'store_code', 64],
            'google_regional_inventory' => ['regional', 'region_id', 100],
            default => throw new Failure('inventory_template_required'),
        };
        if (strlen($location) > $maxLength || $kind === 'regional' && strlen($location) < 2) {
            throw new Failure('invalid_inventory_location');
        }
        $runId = (int)$profile['published_id'];
        if ($runId < 1 || ($confirmedRun !== null && $confirmedRun !== $runId)) {
            throw new Failure('inventory_publication_changed');
        }
        if ($this->pilot->run($id)['status'] !== 'ready') {
            throw new Failure('inventory_pilot_not_ready');
        }
        $run = $this->profiles->run($runId);
        $hash = $run['summary']['offers_hash'] ?? null;
        if (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new Failure('inventory_snapshot_unavailable');
        }
        $row = $this->row($runId, $hash, $sku, $locationField, $location);
        $plan = [
            'profile_id' => $id,
            'revision' => (int)$profile['revision'],
            'run_id' => $runId,
            'connection' => $connection['name'],
            'kind' => $kind,
            'sku' => $sku,
            'location' => $location,
            'attributes' => Payload::attributes($kind, $row, $definition['mapping']),
        ];
        $plan['approval_sha256'] = hash('sha256', json_encode(
            [$connection['fingerprint'], $hash, $plan],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
        return $plan;
    }

    private function row(int $run, string $expectedHash, string $sku, string $locationField, string $location): array
    {
        $stream = @fopen($this->artifacts->path($run, 'offers.jsonl'), 'rb');
        if ($stream === false) {
            throw new Failure('inventory_snapshot_unavailable');
        }
        try {
            $checksum = hash_init('sha256');
            $match = null;
            while (($line = fgets($stream, self::MAX_RECORD_BYTES + 1)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    throw new Failure('invalid_inventory_snapshot');
                }
                hash_update($checksum, $line);
                $data = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($data) || !is_string($data['id'] ?? null) || !is_string($data[$locationField] ?? null)
                    || array_filter($data, 'is_string') !== $data
                ) {
                    throw new Failure('invalid_inventory_snapshot');
                }
                if ($data['id'] === $sku && $data[$locationField] === $location) {
                    if ($match !== null) {
                        throw new Failure('duplicate_inventory_offer');
                    }
                    $match = $data;
                }
            }
            if (!feof($stream) || !hash_equals($expectedHash, hash_final($checksum))) {
                throw new Failure('inventory_snapshot_changed');
            }
            return $match ?? throw new Failure('inventory_offer_not_found');
        } catch (JsonException) {
            throw new Failure('invalid_inventory_snapshot');
        } finally {
            fclose($stream);
        }
    }
}
