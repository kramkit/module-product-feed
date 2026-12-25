<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Magento\Framework\App\RequestInterface;

class Visit
{
    public function __construct(
        private readonly Config $config,
        private readonly Links $links,
        private readonly Consent $consent,
        private readonly Ledger $ledger
    ) {
    }

    public function capture(int $store, RequestInterface $request, string $token): void
    {
        if ($this->config->store($store) === null || !$request->isSecure()) {
            return;
        }
        $visitor = $this->consent->visitor($store);
        if (!$this->consent->allowed($store, $request)) {
            if ($visitor !== null) {
                $this->forget($store, $visitor);
            }
            return;
        }
        $claim = $this->links->verify($token, $store);
        if ($claim === null || !$this->ledger->enabledProfiles($store, [$claim['profile_id']])) {
            return;
        }
        $visitor ??= bin2hex(random_bytes(16));
        $this->consent->remember($store, $visitor);
        $this->ledger->record($claim['profile_id'], $store, $claim['product_id'], $visitor, time());
    }

    public function forget(int $store, string $visitor): void
    {
        try {
            $this->ledger->forget($store, $visitor);
        } finally {
            $this->consent->clear($store);
        }
    }
}
