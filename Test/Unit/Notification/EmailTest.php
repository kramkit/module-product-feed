<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Notification;

use KramKit\ProductFeed\Model\Notification\Email;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class EmailTest extends TestCase
{
    public function testDisabledInvalidOrUnmatchedConfigurationCannotReserveOrSend(): void
    {
        $factory = $this->createMock(TransportBuilderFactory::class);
        $factory->expects(self::never())->method('create');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');
        foreach ([
            null,
            ['enabled' => 'true', 'profiles' => [8 => $this->settings()]],
            ['enabled' => true, 'profiles' => [3 => $this->settings()]],
            $this->config(['store_id' => 5]),
            $this->config(['store_id' => '4']),
            $this->config(['events' => ['blocked']]),
            $this->config(['events' => ['review', '*']]),
            $this->config(['recipients' => ['valid@example.test', "ops@example.test\r\nBcc: bad@example.test"]]),
        ] as $config) {
            $service = new Email(
                $this->deployment($config),
                $this->createStub(FlagManager::class),
                $locks,
                $factory,
                new NullLogger()
            );
            $service->completed($this->profile(), $this->feedRun('review', 12));
        }

        $service = new Email(
            $this->deployment($this->config()),
            $this->createStub(FlagManager::class),
            $locks,
            $factory,
            new NullLogger()
        );
        $service->completed($this->profile(), ['profile_id' => 3] + $this->feedRun('review', 12));
        $service->completed($this->profile(), ['profile_id' => '8-extra'] + $this->feedRun('review', 12));
        $service->completed(['definition' => ['store_id' => '4-extra']] + $this->profile(), $this->feedRun('review', 12));
        $service->completed($this->profile(), $this->feedRun('unchanged', 12));
        $service->delivery($this->profile(), 12, 0, true);
    }

    public function testEmailUsesOnlyScopedSafeFieldsAndDeduplicatesAddresses(): void
    {
        $profile = $this->profile() + ['private_url' => 'https://private.example.test/feed/key'];
        $run = $this->feedRun('review', 12) + [
            'summary' => ['reason' => 'Private supplier secret', 'products' => ['Private SKU']],
        ];
        $builder = $this->createMock(TransportBuilder::class);
        $builder->expects(self::once())->method('setTemplateIdentifier')->with('kramkit_product_feed_outcome')->willReturnSelf();
        $builder->expects(self::once())->method('setTemplateOptions')->with(['area' => 'frontend', 'store' => 4])->willReturnSelf();
        $builder->expects(self::once())->method('setTemplateVars')->with([
            'profile_id' => 8, 'store_id' => 4, 'run_id' => 12, 'remote_id' => 0, 'review' => true,
        ])->willReturnSelf();
        $builder->expects(self::once())->method('setFromByScope')->with('support', 4)->willReturnSelf();
        $builder->expects(self::once())->method('addTo')->with('ops@example.test')->willReturnSelf();
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $builder->expects(self::once())->method('getTransport')->willReturn($transport);
        $factory = $this->createMock(TransportBuilderFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($builder);
        $flags = $this->createMock(FlagManager::class);
        $flags->expects(self::once())->method('getFlagData')->with('kramkit_feed_mail_8_4_0_review')->willReturn(null);
        $flags->expects(self::once())->method('saveFlag')->with('kramkit_feed_mail_8_4_0_review', 12)->willReturn(true);
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_feed_mail_8_4_0_review', 0)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_feed_mail_8_4_0_review')->willReturn(true);

        $service = new Email(
            $this->deployment($this->config(['recipients' => ['ops@example.test', 'OPS@EXAMPLE.TEST'], 'sender' => 'support'])),
            $flags,
            $locks,
            $factory,
            new NullLogger()
        );
        $service->completed($profile, $run);
    }

    public function testReplaysAreSuppressedAndDeliverySuccessCanFollowTerminalFailure(): void
    {
        $flags = $this->recordingFlags();
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::exactly(6))->method('sendMessage');
        $factory = $this->factory($transport);
        $service = new Email(
            $this->deployment($this->config()),
            $flags,
            $locks,
            $factory,
            new NullLogger()
        );
        $profile = $this->profile();
        $service->completed($profile, $this->feedRun('review', 12));
        $service->completed($profile, $this->feedRun('review', 12));
        $service->completed($profile, $this->feedRun('published', 12));
        $service->delivery($profile, 12, 7, false);
        $service->delivery($profile, 12, 7, false);
        $service->delivery($profile, 11, 7, false);
        $service->delivery($profile, 12, 7, true);
        $service->delivery($profile, 12, 7, true);
        $service->delivery($profile, 12, 9, true);
        $service->delivery($profile, 13, 7, true);
    }

    public function testTransportFailureIsContainedAndOtherAllowlistedRecipientsAreAttempted(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $attempt = 0;
        $transport->expects(self::exactly(2))->method('sendMessage')->willReturnCallback(
            static function () use (&$attempt): void {
                if (++$attempt === 1) {
                    throw new \RuntimeException('SMTP rejected private-address@example.test');
                }
            }
        );
        $factory = $this->factory($transport);
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Product feed email delivery failed.', [
            'profile_id' => 8, 'store_id' => 4, 'run_id' => 12, 'event' => 'failed',
        ]);
        $service = new Email(
            $this->deployment($this->config(['recipients' => ['first@example.test', 'second@example.test']])),
            $this->recordingFlags(),
            $locks,
            $factory,
            $logger
        );

        $service->completed($this->profile(), $this->feedRun('failed', 12));
        $service->completed($this->profile(), $this->feedRun('failed', 12));
    }

    private function factory(TransportInterface $transport): TransportBuilderFactory
    {
        $builder = $this->createStub(TransportBuilder::class);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setTemplateVars', 'setFromByScope', 'addTo'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getTransport')->willReturn($transport);
        $factory = $this->createStub(TransportBuilderFactory::class);
        $factory->method('create')->willReturn($builder);
        return $factory;
    }

    private function recordingFlags(): FlagManager
    {
        $runs = [];
        $flags = $this->createStub(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(static function (string $key) use (&$runs): ?int {
            return $runs[$key] ?? null;
        });
        $flags->method('saveFlag')->willReturnCallback(static function (string $key, int $run) use (&$runs): bool {
            $runs[$key] = $run;
            return true;
        });
        return $flags;
    }

    private function deployment(?array $config): DeploymentConfig
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnMap([['kramkit_feed_notifications', null, $config]]);
        return $deployment;
    }

    private function config(array $profile = []): array
    {
        return ['enabled' => true, 'profiles' => [8 => $profile + $this->settings()]];
    }

    private function settings(): array
    {
        return [
            'store_id' => 4,
            'events' => ['published', 'blocked', 'failed', 'review', 'remote_success', 'remote_failure'],
            'recipients' => ['ops@example.test'],
        ];
    }

    private function profile(): array
    {
        return ['id' => '8', 'definition' => ['name' => 'Private operator profile name', 'store_id' => 4]];
    }

    private function feedRun(string $status, int $id): array
    {
        return ['id' => $id, 'status' => $status, 'profile_id' => '8'];
    }
}
