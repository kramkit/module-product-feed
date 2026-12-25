<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

interface Adapter
{
    /** Stable account and market coordinates only. Never return secrets. */
    public function identity(array $settings): array;

    /** Build a credential-free, deterministic command without network access. */
    public function plan(array $settings, array $row): array;

    /** Return an operation ID for asynchronous providers. Acceptance still needs readback. */
    public function apply(array $settings, array $plan): ?string;

    /** @return array{matched:bool, price:?string, quantity:?int} */
    public function observe(array $settings, array $plan, ?string $operation = null): array;
}
