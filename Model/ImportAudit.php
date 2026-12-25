<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class ImportAudit implements ObserverInterface
{
    public function __construct(private readonly Profiles $profiles, private readonly LoggerInterface $logger)
    {
    }

    public function execute(Observer $observer): void
    {
        $this->queue();
    }

    public function afterApply(object $subject, array $result): array
    {
        if (in_array($result['status'] ?? '', ['completed', 'partial'], true)) {
            $this->queue();
        }
        return $result;
    }

    public function afterScheduled(object $subject, ?array $result): ?array
    {
        return $result ? $this->afterApply($subject, $result) : $result;
    }

    private function queue(): void
    {
        try {
            $this->profiles->queueImports();
        } catch (\Throwable $error) {
            $this->logger->error('Cannot queue post-import feed audit.', ['exception' => $error]);
        }
    }
}
