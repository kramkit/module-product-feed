<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Cron;

use KramKit\ProductFeed\Model\Monitor;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Psr\Log\LoggerInterface;

class Generate
{
    public function __construct(
        private readonly Monitor $monitor,
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $this->monitor->heartbeat();
        foreach ($this->profiles->due() as $id) {
            try {
                $this->runner->execute((int)$id);
            } catch (\Throwable $error) {
                $this->logger->warning('Product feed job unavailable.', ['profile' => $id, 'exception' => $error]);
            }
        }
    }
}
