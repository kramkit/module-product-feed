<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Cron;

use KramKit\ProductFeed\Model\Listing\Journal;
use KramKit\ProductFeed\Model\Listing\Workflow;
use KramKit\ProductFeed\Model\Remote\Connection;
use Psr\Log\LoggerInterface;

class Listings
{
    public function __construct(
        private readonly Connection $connections,
        private readonly Journal $journal,
        private readonly Workflow $workflow,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $deadline = microtime(true) + 40;
        try {
            $accounts = array_filter($this->connections->all(), static fn(array $settings): bool =>
                isset($settings['listing_profile_id']) && ($settings['observe_listings'] ?? false) === true);
        } catch (\Throwable) {
            $this->logger->warning('The seller connection configuration could not be read.');
            return;
        }
        $accounts = array_values($accounts);
        $count = count($accounts);
        for ($i = 0; $i < $count; ++$i) {
            $account = $accounts[($i + intdiv(time(), 60)) % $count];
            $id = $account['listing_profile_id'];
            foreach ($this->journal->recent($id, $account['fingerprint'], true) as $row) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                try {
                    $this->workflow->execute('observe', $id, $account['name'], $row['sku']);
                } catch (\Throwable) {
                    $this->logger->warning('Scheduled listing readback was unavailable.', ['profile' => $id]);
                    break;
                }
            }
        }
    }
}
