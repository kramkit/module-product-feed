<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Marketplace\Registry;
use KramKit\ProductFeed\Model\Remote\Failure;

class Providers
{
    public function __construct(
        private readonly Amazon $amazon,
        private readonly Ebay $ebay,
        private readonly Walmart $walmart,
        private readonly Allegro $allegro,
        private readonly Kaufland $kaufland
    ) {
    }

    public function get(string $type): Provider
    {
        if (!Registry::supports($type)) {
            throw new Failure('unknown_listing_provider');
        }
        return $this->{$type};
    }
}
