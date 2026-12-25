<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

class Failure extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly bool $retryable = false,
        public readonly bool $connectionWide = false,
        public readonly int $retryAfter = 0,
        public readonly int $httpStatus = 0
    ) {
        parent::__construct($reason);
    }

    public function nextAttempt(int $attempt): ?string
    {
        if (!$this->retryable || $attempt >= 8) {
            return null;
        }
        $delay = min(3600, 30 * (2 ** $attempt));
        return gmdate('Y-m-d H:i:s', time() + max($this->retryAfter, $delay));
    }
}
