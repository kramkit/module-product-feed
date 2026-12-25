<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Cron;

use KramKit\ProductFeed\Model\Remote\Service;
use Psr\Log\LoggerInterface;

class Remote
{
    public function __construct(private readonly Service $remote, private readonly LoggerInterface $logger)
    {
    }

    public function execute(): void
    {
        try {
            $connections = $this->remote->automatic();
        } catch (\Throwable) {
            $this->logger->warning('Product feed remote deployment configuration is unavailable.');
            return;
        }
        if (!$connections) {
            return;
        }
        $count = count($connections);
        $offset = intdiv(time(), 60) % $count;
        $deadline = microtime(true) + 45;
        for ($index = 0; $index < $count; $index++) {
            $remaining = (int)($deadline - microtime(true));
            if ($remaining < 1) {
                break;
            }
            $connection = $connections[($offset + $index) % $count];
            try {
                $this->remote->sync(
                    $connection['profile_id'],
                    $connection['name'],
                    seconds: min(15, $remaining),
                    report: false
                );
            } catch (\Throwable) {
                $this->logger->warning('Product feed remote job unavailable.', [
                    'profile' => $connection['profile_id'],
                    'connection' => $connection['name'],
                ]);
            }
        }
    }
}
