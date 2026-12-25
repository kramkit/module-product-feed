<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

interface Provider
{
    /** Deterministic local command with sku, price and quantity. Never include credentials. */
    public function plan(array $settings, array $row): array;

    /** Remote preflight without a listing write. */
    public function check(array $settings, array $plan): array;

    /** Execute at most one remote mutation. Return state, code and the cumulative receipt. */
    public function advance(array $settings, array $plan, array $receipt): array;

    /** Read back remote progress. An empty receipt means an interrupted initial attempt. */
    public function observe(array $settings, array $plan, array $receipt): array;
}
