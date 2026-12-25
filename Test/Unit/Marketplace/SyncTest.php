<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Marketplace;

use KramKit\ProductFeed\Model\Marketplace\Adapter;
use KramKit\ProductFeed\Model\Marketplace\Allocation;
use KramKit\ProductFeed\Model\Marketplace\Registry;
use KramKit\ProductFeed\Model\Marketplace\Sync;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Ledger;
use PHPUnit\Framework\TestCase;

final class SyncTest extends TestCase
{
    private const SETTINGS = ['type' => 'allegro'];
    private const PLAN = ['sku' => 'P1', 'price' => '50.00 PLN', 'quantity' => 2];

    private function fixture(Adapter $adapter, array &$writes): array
    {
        $plan = json_encode(self::PLAN, JSON_THROW_ON_ERROR);
        $item = ['sku' => 'P1', 'payload' => $plan, 'desired_hash' => hash('sha256', $plan),
            'attempts' => 0, 'handle' => null, 'state' => 'queued'];
        $registry = $this->createStub(Registry::class);
        $registry->method('get')->willReturn($adapter);
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('work')->with(1, 2, false, 20, 'P1')->willReturn([$item]);
        $ledger->expects(self::atLeastOnce())->method('change')->willReturnCallback(
            static function (int $id, string $sku, array $values) use (&$writes): void {
                self::assertSame([1, 'P1'], [$id, $sku]);
                $writes[] = $values;
            }
        );
        $allocation = $this->createStub(Allocation::class);
        $allocation->method('forProfile')->willReturn(null);
        return [new Sync($registry, $ledger, $allocation), $item];
    }

    public function testPendingHandleSurvivesUntilAnIndependentReadMatchesBothValues(): void
    {
        $writes = [];
        $adapter = $this->createMock(Adapter::class);
        $adapter->expects(self::once())->method('apply')->willReturn('operation-1');
        $adapter->expects(self::exactly(2))->method('observe')->with(self::SETTINGS, self::PLAN, 'operation-1')
            ->willReturn(['matched' => true, 'quantity' => 3, 'price' => '50.00 PLN'],
                ['matched' => true, 'quantity' => 2, 'price' => '50.00 PLN']);
        [$sync, $item] = $this->fixture($adapter, $writes);
        $sync->submit(self::SETTINGS, 1, 2, microtime(true) + 5, 'P1', static fn() => true, []);
        self::assertCount(2, $writes);
        self::assertSame('confirming', $writes[0]['state']);
        self::assertSame('operation-1', $writes[1]['handle']);
        self::assertGreaterThan(Ledger::now(), $writes[1]['retry_at']);
        $waiting = $writes[1] + $writes[0] + $item;
        $sync->confirm(self::SETTINGS, 1, $waiting);
        self::assertSame('confirming', $writes[2]['state']);
        self::assertArrayNotHasKey('handle', $writes[2]);
        $sync->confirm(self::SETTINGS, 1, $writes[2] + $waiting);
        self::assertSame('applied', $writes[3]['state']);
        self::assertSame($item['desired_hash'], $writes[3]['applied_hash']);
        self::assertNull($writes[3]['handle']);
    }

    public function testLostResponseRemainsInReadbackInsteadOfAutomaticResubmission(): void
    {
        $writes = [];
        $adapter = $this->createMock(Adapter::class);
        $adapter->expects(self::once())->method('apply')->willThrowException(new Failure('transport_unavailable', true, true));
        $adapter->expects(self::never())->method('observe');
        [$sync, $item] = $this->fixture($adapter, $writes);
        try {
            $sync->submit(self::SETTINGS, 1, 2, microtime(true) + 5, 'P1', static fn() => true, []);
            self::fail('The connection failure was suppressed.');
        } catch (Failure $failure) {
            self::assertSame('transport_unavailable', $failure->reason);
        }
        $waiting = $writes[1] + $writes[0] + $item;
        self::assertSame('confirming', $waiting['state']);
        self::assertSame($item['desired_hash'], $waiting['submitted_hash']);
        self::assertGreaterThan(Ledger::now(), $waiting['retry_at']);
    }
}
