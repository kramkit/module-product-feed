<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Cron;

use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Insights\Report;
use Magento\AdminNotification\Model\InboxFactory;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

class Insights
{
    private const LOCK = 'kramkit_product_feed_insights';

    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly Report $report,
        private readonly FlagManager $flags,
        private readonly InboxFactory $inbox,
        private readonly ResourceConnection $resource,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        if ($this->deployment->get(Config::ROOT . '/insights_admin_alerts') !== true
            || !$this->locks->lock(self::LOCK, 0)) {
            return;
        }

        try {
            $report = $this->report->run(alertsOnly: true);
            $through = $report['windows_utc']['recent']['through'];
            foreach ($report['profiles'] as $profile) {
                if (!$profile['signals']) {
                    continue;
                }
                try {
                    $this->notify($profile, $through);
                } catch (\Throwable $error) {
                    $this->logger->error('Feed insight inbox alert failed.', [
                        'profile_id' => $profile['profile_id'], 'exception' => $error,
                    ]);
                }
            }
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    private function notify(array $profile, string $through): void
    {
        $id = $profile['profile_id'];
        $key = 'kramkit_feed_insights_' . $id . '_' . $profile['store_id'];
        $lastSent = (array)$this->flags->getFlagData($key);
        $cooldown = (new \DateTimeImmutable($through, new \DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d');
        $changes = [];
        $lines = [];
        foreach ($profile['signals'] as $signal) {
            $code = $signal['code'];
            if (($lastSent[$code] ?? '') > $cooldown) {
                continue;
            }
            $changes[$code] = $through;
            $lines[] = $signal['title'] . '. ' . $signal['next_step'];
        }
        if (!$changes) {
            return;
        }

        // The inbox and flags use the same default connection. Commit both writes together.
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $this->inbox->create()->addMinor(
                (string)__('Feed profile %1 needs review for the week ending %2 UTC', $id, $through),
                implode(' ', $lines) . ' ' . (string)__('Open Catalog > Product Feeds and review Feed insights for this profile.')
            );
            $this->flags->saveFlag($key, $changes + $lastSent);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
