<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Insights;

use KramKit\ProductFeed\Cron\Insights;
use KramKit\ProductFeed\Model\Insights\Report;
use Magento\AdminNotification\Model\Inbox;
use Magento\AdminNotification\Model\InboxFactory;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CronTest extends TestCase
{
    public function testDeduplicatesPreviouslySentSignalsInTheSameProfileAndStore(): void
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn(true);
        $report = $this->createMock(Report::class);
        $report->expects(self::exactly(2))->method('run')->with(null, null, null, true)->willReturn([
            'windows_utc' => ['recent' => ['through' => '2026-04-10']],
            'profiles' => [[
                'profile_id' => 2,
                'store_id' => 3,
                'signals' => [
                    ['code' => 'clicks_down', 'title' => 'Clicks fell', 'next_step' => 'Check links.'],
                    ['code' => 'orders_down', 'title' => 'Orders fell', 'next_step' => 'Test checkout.'],
                ],
            ]],
        ]);
        $flags = $this->createMock(FlagManager::class);
        $flags->expects(self::exactly(2))->method('getFlagData')->with('kramkit_feed_insights_2_3')
            ->willReturnOnConsecutiveCalls(
                ['clicks_down' => '2026-04-09', 'orders_down' => '2026-04-03'],
                ['clicks_down' => '2026-04-09', 'orders_down' => '2026-04-10']
            );
        $flags->expects(self::once())->method('saveFlag')->with(
            'kramkit_feed_insights_2_3',
            ['orders_down' => '2026-04-10', 'clicks_down' => '2026-04-09']
        )->willReturn(true);
        $inbox = $this->createMock(Inbox::class);
        $inbox->expects(self::once())->method('addMinor')->with(
            'Feed profile 2 needs review for the week ending 2026-04-10 UTC',
            'Orders fell. Test checkout. Open Catalog > Product Feeds and review Feed insights for this profile.'
        )->willReturnSelf();
        $factory = $this->createStub(InboxFactory::class);
        $factory->method('create')->willReturn($inbox);
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::exactly(2))->method('lock')->with('kramkit_product_feed_insights', 0)->willReturn(true);
        $locks->expects(self::exactly(2))->method('unlock')->with('kramkit_product_feed_insights')->willReturn(true);

        $cron = new Insights($deployment, $report, $flags, $factory, $resource, $locks, new NullLogger());
        $cron->execute();
        $cron->execute();
    }

    public function testDisabledDeploymentSkipsLockAndReport(): void
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn(null);
        $report = $this->createMock(Report::class);
        $report->expects(self::never())->method('run');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');

        $cron = new Insights(
            $deployment,
            $report,
            $this->createStub(FlagManager::class),
            $this->createStub(InboxFactory::class),
            $this->createStub(ResourceConnection::class),
            $locks,
            new NullLogger()
        );
        $cron->execute();
    }
}
