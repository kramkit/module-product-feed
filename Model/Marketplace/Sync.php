<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Ledger;

/** A separate read must confirm the account's price and stock before marking an update applied. */
class Sync
{
    public function __construct(
        private readonly Registry $adapters,
        private readonly Ledger $ledger,
        private readonly Allocation $allocation
    ) {
    }

    public function plan(array $connection, array $row): array
    {
        if (!in_array($row['availability'] ?? null, ['in_stock', 'out_of_stock'], true)
            || ($row['availability'] === 'out_of_stock' && Offer::quantity($row['quantity'] ?? null) !== 0)
        ) {
            throw new Failure('invalid_offer_availability');
        }
        return $this->adapters->get($connection['type'])->plan($connection, $row);
    }

    public function read(array $connection, array $plan, ?string $operation = null): array
    {
        $seen = $this->adapters->get($connection['type'])->observe($connection, $plan, $operation);
        $ok = $seen['matched'] === true && $seen['quantity'] === $plan['quantity'] && $seen['price'] === $plan['price'];
        return ['result' => $ok ? 'matches' : 'price_or_stock_differs',
            'price' => $seen['price'] ?? null, 'quantity' => $seen['quantity'] ?? null];
    }

    /** Never replace an in-flight command with a newer snapshot. */
    public function drain(array $settings, int $remote, float $deadline, ?string $sku): bool
    {
        foreach ($this->ledger->confirmations($remote, $sku) as $item) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->confirm($settings, $remote, $item);
        }
        return !$this->ledger->confirmations($remote, null, true);
    }

    public function submit(
        array $settings,
        int $remote,
        int $run,
        float $deadline,
        ?string $sku,
        callable $current,
        array $definition
    ): void {
        $allocate = $this->allocation->forProfile($definition);
        $adapter = $this->adapters->get($settings['type']);
        foreach ($this->ledger->work($remote, $run, false, 20, $sku) as $item) {
            if (microtime(true) >= $deadline || !$current()) {
                break;
            }
            $plan = $this->decode($item);
            if ($allocate && $allocate($plan['sku'], $plan['quantity']) !== $plan['quantity']) {
                $this->ledger->change($remote, $item['sku'], [
                    'state' => 'failed', 'error_code' => 'allocation_changed', 'retry_at' => null,
                ]);
                continue;
            }
            // A crashed process must check the destination before sending another write.
            $waiting = [
                'state' => 'confirming', 'submitted_hash' => $item['desired_hash'], 'handle' => null,
                'attempts' => 0, 'retry_at' => null, 'error_code' => null, 'observed_at' => null, 'observation' => null,
            ];
            $this->ledger->change($remote, $item['sku'], $waiting);
            try {
                $operation = $adapter->apply($settings, $plan);
            } catch (Failure $failure) {
                if (in_array($failure->reason, ['transport_unavailable', 'invalid_remote_response'], true)
                    || $failure->httpStatus >= 500 || $failure->httpStatus === 408) {
                    $this->ledger->change($remote, $item['sku'], [
                        'error_code' => $failure->reason, 'retry_at' => gmdate('Y-m-d H:i:s', time() + 60),
                    ]);
                    throw $failure;
                }
                $attempt = (int)$item['attempts'] + 1;
                $retry = $failure->nextAttempt($attempt);
                $this->ledger->change($remote, $item['sku'], [
                    'state' => $retry === null ? 'failed' : 'retry', 'error_code' => $failure->reason,
                    'attempts' => $attempt, 'retry_at' => $retry, 'submitted_hash' => null,
                ]);
                if ($failure->connectionWide) {
                    throw $failure;
                }
                continue;
            }
            if ($operation !== null) {
                $this->ledger->change($remote, $item['sku'], [
                    'handle' => $operation, 'retry_at' => gmdate('Y-m-d H:i:s', time() + 30),
                ]);
                continue;
            }
            if (microtime(true) < $deadline) {
                $this->confirm($settings, $remote, $waiting + $item);
            }
        }
    }

    public function confirm(array $settings, int $remote, array $item): void
    {
        $attempt = (int)$item['attempts'] + 1;
        $plan = $this->decode($item);
        try {
            $result = $this->read($settings, $plan, $item['handle']);
            $matched = $result['result'] === 'matches';
            $failure = new Failure('readback_differs', true);
        } catch (Failure $failure) {
            $result = ['result' => 'lookup_failed', 'code' => $failure->reason];
            $matched = false;
        }
        $retry = $matched ? null : $failure->nextAttempt($attempt);
        $values = [
            'state' => $matched ? 'applied' : ($retry ? 'confirming' : 'unconfirmed'),
            'error_code' => $matched ? null : $failure->reason, 'attempts' => $matched ? 0 : $attempt,
            'observed_at' => Ledger::now(), 'observation' => json_encode($result, JSON_THROW_ON_ERROR),
            'retry_at' => $retry,
        ];
        if ($matched) {
            $values += ['handle' => null, 'submitted_hash' => null, 'applied_at' => Ledger::now(),
                'applied_hash' => $item['desired_hash']];
        } elseif (!$retry && !$failure->retryable && !$failure->connectionWide) {
            $values += ['handle' => null, 'submitted_hash' => null];
        }
        $this->ledger->change($remote, $item['sku'], $values);
        if (!$matched && $failure->connectionWide) {
            throw $failure;
        }
    }

    private function decode(array $item): array
    {
        if (!hash_equals($item['desired_hash'], hash('sha256', $item['payload']))) {
            throw new Failure('marketplace_checksum_mismatch', false, true);
        }
        $plan = json_decode($item['payload'], true, 32, JSON_THROW_ON_ERROR);
        if (($plan['sku'] ?? null) !== $item['sku']) {
            throw new Failure('marketplace_offer_mismatch', false, true);
        }
        return $plan;
    }
}
