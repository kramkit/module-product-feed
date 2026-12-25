<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Optimization;

use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Optimization\Approval;
use KramKit\ProductFeed\Model\Optimization\Recommendations;
use KramKit\ProductFeed\Model\Optimization\ReviewCsv;
use KramKit\ProductFeed\Model\Optimization\Snapshot;
use KramKit\ProductFeed\Model\Optimization\Store;
use KramKit\ProductFeed\Model\Optimization\Workflow;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class WorkflowTest extends TestCase
{
    public function testRepeatedQueueRequestReusesIdenticalScope(): void
    {
        $jobs = $this->createMock(Store::class);
        $jobs->expects(self::once())->method('find')->with(2, 3, 5, Recommendations::TITLE)->willReturn(8);
        $jobs->expects(self::once())->method('get')->with(8)->willReturn(['state' => 'ready']);
        $jobs->expects(self::never())->method('create');
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('locked')->willReturnCallback(fn(int $id, callable $action) => $action($this->profile()));
        $pilot = $this->createMock(Pilot::class);
        $pilot->expects(self::never())->method('run');
        self::assertSame(['job_id' => 8, 'existing' => true, 'state' => 'ready'],
            $this->workflow($profiles, $jobs, $pilot)->enqueue(2, Recommendations::TITLE, null, false));
    }

    public function testPublishedRunChangeMarksQueuedJobStaleBeforeReadingOffers(): void
    {
        $jobs = $this->createMock(Store::class);
        $job = $this->job();
        $jobs->method('get')->willReturnCallback(static function () use (&$job): array {
            return $job;
        });
        $jobs->expects(self::once())->method('change')->with(8, 'stale', 'source_changed')
            ->willReturnCallback(static function () use (&$job): void {
                $job['state'] = 'stale';
                $job['issue'] = 'source_changed';
            });
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('locked')->willReturnCallback(fn(int $id, callable $action) => $action(['published_id' => 6] + $this->profile()));
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::never())->method('page');
        $result = $this->workflow($profiles, $jobs, null, $snapshot)->work(8);
        self::assertSame('stale', $result['state']);
        self::assertSame(0, $result['scanned']);
    }

    public function testJobReadsOnlyABoundedPageAndAdvancesItsCheckpoint(): void
    {
        $jobs = $this->createMock(Store::class);
        $job = $this->job();
        $jobs->method('get')->willReturnCallback(static function () use (&$job): array {
            return $job;
        });
        $offered = [['id' => 'TEST-01', 'title' => 'Lamp']];
        $profiles = $this->createMock(Profiles::class);
        $profiles->method('locked')->willReturnCallback(fn(int $id, callable $action) => $action($this->profile()));
        $profiles->method('run')->with(5)->willReturn($this->publishedRun());
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::once())->method('page')->with($job, 100)->willReturn(['rows' => $offered, 'cursor' => 42]);
        $drafts = $this->createMock(Recommendations::class);
        $drafts->expects(self::once())->method('draft')->with($offered, 'google', Recommendations::TITLE)->willReturn([]);
        $jobs->expects(self::once())->method('savePage')->with($job, [], 42, 1, false)
            ->willReturnCallback(static function () use (&$job): void {
                $job['scanned'] = 1;
            });
        $result = $this->workflow($profiles, $jobs, null, $snapshot, $drafts)->work(8);
        self::assertSame(1, $result['scanned']);
    }

    public function testApprovalRefusesAStalePublicationEvenAtTheSameRevision(): void
    {
        $jobs = $this->createMock(Store::class);
        $jobs->method('get')->with(8, true)->willReturn(['state' => 'ready'] + $this->job());
        $jobs->expects(self::never())->method('selected');
        $jobs->expects(self::never())->method('decide');
        $profiles = $this->createMock(Profiles::class);
        $profiles->expects(self::once())->method('revise')->with(2, 3, self::callback('is_callable'))
            ->willReturnCallback(fn(int $id, int $revision, callable $change) => $change(['published_id' => 6] + $this->profile()));
        $this->expectException(LocalizedException::class);
        $this->workflow($profiles, $jobs)->decide(8, ['TEST-01'], true);
    }

    public function testApprovalCanContinueAcrossPagesUntilAnUnrelatedRevision(): void
    {
        $job = ['state' => 'ready'] + $this->job();
        $profile = $this->profile();
        $jobs = $this->createMock(Store::class);
        $jobs->method('get')->willReturnCallback(static function () use (&$job): array {
            return $job;
        });
        $jobs->expects(self::exactly(2))->method('selected')->willReturnCallback(static fn(int $jobId, array $skus): array => [
            ['id' => $skus[0] === 'TEST-01' ? 1 : 2, 'sku' => $skus[0], 'title' => 'Approved ' . $skus[0], 'description' => ''],
        ]);
        $jobs->expects(self::exactly(2))->method('decide');
        $jobs->expects(self::exactly(2))->method('advanceReview')
            ->willReturnCallback(static function (int $jobId, array $checkpoint, int $revision) use (&$job): void {
                $job['checkpoint']['review_revision'] = $revision;
            });
        $profiles = $this->createMock(Profiles::class);
        $profiles->method('run')->with(5)->willReturn($this->publishedRun());
        $profiles->expects(self::exactly(3))->method('revise')
            ->willReturnCallback(static function (int $id, int $revision, callable $change) use (&$profile): int {
                if ($revision !== $profile['revision']) {
                    throw new LocalizedException(__('The profile changed. Reload it before continuing.'));
                }
                $profile['definition'] = $change($profile);
                ++$profile['revision'];
                return $id;
            });
        $pilot = $this->createMock(Pilot::class);
        $pilot->expects(self::once())->method('run')->with(2)->willReturn(['status' => 'ready']);
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::once())->method('intact')->willReturn(true);
        $workflow = $this->workflow($profiles, $jobs, $pilot, $snapshot);
        self::assertSame(4, $workflow->decide(8, ['TEST-01'], true)['profile_revision']);
        self::assertSame(5, $workflow->decide(8, ['TEST-02'], true)['profile_revision']);
        self::assertStringContainsString('Approved TEST-01', $profile['definition']['supplement_copy_data']);
        self::assertStringContainsString('Approved TEST-02', $profile['definition']['supplement_copy_data']);
        ++$profile['revision'];
        $this->expectException(LocalizedException::class);
        $workflow->decide(8, ['TEST-03'], true);
    }

    private function workflow(
        Profiles $profiles,
        Store $jobs,
        ?Pilot $pilot = null,
        ?Snapshot $snapshot = null,
        ?Recommendations $drafts = null
    ): Workflow {
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getIsActive')->willReturn(true);
        $stores->method('getStore')->willReturn($store);
        return new Workflow($profiles, $pilot ?? $this->createStub(Pilot::class), $snapshot ?? $this->createStub(Snapshot::class),
            $jobs, $drafts ?? $this->createStub(Recommendations::class), new Approval(), new ReviewCsv($jobs), $locks, $stores);
    }

    private function profile(): array
    {
        return ['revision' => 3, 'published_id' => 5, 'definition' => ['store_id' => 1, 'channel' => 'google']];
    }

    private function job(): array
    {
        return ['id' => 8, 'profile_id' => 2, 'revision' => 3, 'run_id' => 5, 'mode' => Recommendations::TITLE,
            'state' => 'queued', 'scanned' => 0, 'issue' => null, 'updated_at' => '2026-12-25 12:00:00',
            'checkpoint' => ['hash' => 'sealed', 'feed_hash' => 'feed', 'bytes' => 500, 'target' => 10000]];
    }

    private function publishedRun(): array
    {
        return ['status' => 'published', 'revision' => 3,
            'summary' => ['offers_hash' => 'sealed', 'feed_hash' => 'feed', 'full_at' => time()]];
    }
}
