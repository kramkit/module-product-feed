<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Cron;

use KramKit\ProductFeed\Model\Optimization\Workflow;
use Psr\Log\LoggerInterface;

class Optimize
{
    public function __construct(private readonly Workflow $workflow, private readonly LoggerInterface $logger)
    {
    }

    public function execute(): void
    {
        if (getenv('KRAMKIT_FEED_OPTIMIZATION_CRON') !== '1') {
            return;
        }
        try {
            $this->workflow->workDue();
        } catch (\Throwable) {
            $this->logger->warning('The Product Feed optimization worker could not complete its scheduled batch.');
        }
    }
}
