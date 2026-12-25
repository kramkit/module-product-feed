<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Cron;

use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Psr\Log\LoggerInterface;

class Refresh
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        foreach ($this->profiles->all() as $profile) {
            if ((int)($profile['definition']['refresh_minutes'] ?? 0) !== 2
                || !$profile['published_id'] || $profile['queued'] || !$profile['next_run'] || $profile['next_run'] <= $now
            ) {
                continue;
            }
            $id = (int)$profile['id'];
            try {
                // Runner rechecks timing, revision and publication state under the profile lock.
                $this->runner->refresh($id, scheduled: true);
            } catch (\Throwable $error) {
                $this->logger->warning('Product feed refresh job unavailable.', ['profile' => $id, 'exception' => $error]);
            }
        }
    }
}
