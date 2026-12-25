<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use KramKit\ProductFeed\Model\Remote\Failure;

class Registry
{
    public const TYPES = ['amazon', 'ebay', 'walmart', 'allegro', 'kaufland'];

    public function __construct(
        private readonly Amazon $amazon,
        private readonly Ebay $ebay,
        private readonly Walmart $walmart,
        private readonly Allegro $allegro,
        private readonly Kaufland $kaufland
    ) {
    }

    public static function supports(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    public function get(string $type): Adapter
    {
        if (!self::supports($type)) {
            throw new Failure('unknown_marketplace', false, true);
        }
        return $this->{$type};
    }
}
