<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Optimization;

use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class Workflow
{
    private const MAX_OPENAI_OFFERS = 1000;
    private const MAX_REVIEW_SKUS = 500;
    private const LOCAL_BATCH = 100;
    private const OPENAI_BATCH = 4;
    private const FRESH_SECONDS = 86400;

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Pilot $pilot,
        private readonly Snapshot $snapshot,
        private readonly Store $jobs,
        private readonly Recommendations $recommendations,
        private readonly Approval $approval,
        private readonly ReviewCsv $csv,
        private readonly LockManagerInterface $locks,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function enqueue(int $profileId, string $mode, ?int $maxOffers, bool $sendToOpenAi): array
    {
        if (!in_array($mode, [Recommendations::TITLE, Recommendations::DESCRIPTION, Recommendations::OPENAI], true)
            || ($maxOffers !== null && $maxOffers < 1)) {
            throw new LocalizedException(__('Select an optimization mode and a positive offer limit when needed.'));
        }
        if ($mode === Recommendations::OPENAI) {
            $this->authorizeOpenAi($sendToOpenAi);
            if ($maxOffers === null || $maxOffers > self::MAX_OPENAI_OFFERS) {
                throw new LocalizedException(__('Set --max-offers between 1 and 1,000 before authorizing OpenAI optimization.'));
            }
        }
        try {
            return $this->profiles->locked($profileId, function (array $profile) use ($profileId, $mode, $maxOffers): array {
                $revision = (int)$profile['revision'];
                $runId = (int)$profile['published_id'];
                $existing = $this->jobs->find($profileId, $revision, $runId, $mode);
                if ($existing !== null) {
                    return ['job_id' => $existing, 'existing' => true, 'state' => $this->jobs->get($existing)['state']];
                }
                $pilot = $this->verified($profileId);
                $d = $profile['definition'];
                $fields = Layout::resolve($d['channel'], $d['format'], $d['layout'] ?? '')['fields'];
                if (($mode !== Recommendations::DESCRIPTION && !isset($fields['title']))
                    || ($mode !== Recommendations::TITLE && !isset($fields['description']))) {
                    throw new LocalizedException(__('Publish the content columns required by this optimization mode.'));
                }
                $run = $this->profiles->run($runId);
                $hash = $run['summary']['offers_hash'];
                $checkpoint = $this->snapshot->seal($runId, $hash) + [
                    'hash' => $hash, 'feed_hash' => $run['summary']['feed_hash'],
                    'target' => min($maxOffers ?? PHP_INT_MAX, $pilot['counts']['eligible']),
                ];
                $job = $this->jobs->create($profileId, $revision, $runId, $mode, $checkpoint);
                return ['job_id' => $job, 'existing' => false, 'state' => 'queued', 'target_offers' => $checkpoint['target']];
            });
        } catch (StaleSnapshot) {
            throw new LocalizedException(__('The verified offer snapshot changed or is unavailable. Publish and verify it again.'));
        }
    }

    public function status(int $jobId): array
    {
        $job = $this->jobs->get($jobId, true);
        $profile = $this->profiles->get((int)$job['profile_id']);
        try {
            $this->current($profile, $job);
            $current = true;
        } catch (StaleSnapshot) {
            $current = false;
        }
        return $this->summary($job) + [
            'current_source' => $current,
            'suggestions' => $this->jobs->counts($jobId),
        ];
    }

    public function work(int $jobId): array
    {
        return $this->locked($jobId, fn(): array => $this->process($this->jobs->get($jobId, true)));
    }

    public function workDue(): void
    {
        for ($page = 0; $page < 5; ++$page) {
            $jobId = $this->jobs->due($this->openAiEnabled());
            if ($jobId === null) {
                return;
            }
            $result = $this->locked($jobId, function () use ($jobId, $page): ?array {
                $job = $this->jobs->get($jobId, true);
                if ($job['mode'] === Recommendations::OPENAI && $page > 0) {
                    return null;
                }
                return $this->process($job);
            }, false);
            if ($result === null || $result['mode'] === Recommendations::OPENAI) {
                return;
            }
        }
    }

    public function export(int $jobId, string $path): array
    {
        return $this->locked($jobId, function () use ($jobId, $path): array {
            $job = $this->jobs->get($jobId);
            return ['job_id' => $jobId, 'state' => $job['state'], 'exported' => $this->csv->export($jobId, $path)];
        });
    }

    public function decide(int $jobId, array $skus, bool $approve): array
    {
        $this->validateSkus($skus);
        return $this->locked($jobId, function () use ($jobId, $skus, $approve): array {
            $job = $this->jobs->get($jobId, true);
            $profileId = (int)$job['profile_id'];
            $revision = $this->reviewRevision($job);
            if ($job['state'] !== 'ready') {
                throw new LocalizedException(__('Complete optimization processing before reviewing suggestions.'));
            }
            if ($approve) {
                $this->profiles->revise($profileId, $revision, function (array $profile) use ($jobId, $skus, $job, $profileId, $revision): array {
                    $this->reviewSource($profile, $job, $profileId);
                    $rows = $this->jobs->selected($jobId, $skus);
                    $definition = $this->approval->merge($profile['definition'], $rows);
                    $this->jobs->decide($jobId, $rows, true);
                    $this->jobs->advanceReview($jobId, $job['checkpoint'], $revision + 1);
                    return $definition;
                });
            } else {
                $this->profiles->locked($profileId, function (array $profile) use ($jobId, $skus, $job, $profileId): void {
                    $this->reviewSource($profile, $job, $profileId);
                    $this->jobs->decide($jobId, $this->jobs->selected($jobId, $skus), false);
                }, $revision);
            }
            return ['job_id' => $jobId, 'decision' => $approve ? 'approved' : 'rejected', 'count' => count($skus),
                'profile_revision' => $approve ? $revision + 1 : $revision];
        });
    }

    public function retry(int $jobId, bool $sendToOpenAi): array
    {
        return $this->locked($jobId, function () use ($jobId, $sendToOpenAi): array {
            $job = $this->jobs->get($jobId, true);
            if (!in_array($job['state'], ['failed', 'processing'], true)) {
                throw new LocalizedException(__('Select a failed or interrupted optimization job to retry.'));
            }
            if ($job['mode'] === Recommendations::OPENAI) {
                $this->authorizeOpenAi($sendToOpenAi);
            }
            $this->profiles->locked((int)$job['profile_id'], function (array $profile) use ($job, $jobId): void {
                try {
                    $this->current($profile, $job);
                } catch (StaleSnapshot) {
                    $this->jobs->change($jobId, 'stale', 'source_changed');
                    return;
                }
                $this->jobs->change($jobId, 'queued');
            });
            return $this->summary($this->jobs->get($jobId) + $job);
        });
    }

    private function process(array $job): array
    {
        if ($job['state'] !== 'queued') {
            return $this->summary($job);
        }
        $external = $job['mode'] === Recommendations::OPENAI;
        if ($external && !$this->openAiEnabled()) {
            throw new LocalizedException(__('Enable OpenAI optimization in the worker environment before processing this job.'));
        }
        $id = (int)$job['id'];
        $this->profiles->locked((int)$job['profile_id'], function (array $profile) use ($job, $id, $external): void {
            try {
                $this->current($profile, $job);
                $remaining = $job['checkpoint']['target'] - (int)$job['scanned'];
                if ($remaining < 1) {
                    throw new StaleSnapshot();
                }
                $page = $this->snapshot->page($job, min($remaining, $external ? self::OPENAI_BATCH : self::LOCAL_BATCH));
                $scanned = (int)$job['scanned'] + count($page['rows']);
                $complete = $scanned === $job['checkpoint']['target'];
                if (!$complete && $page['cursor'] === $job['checkpoint']['bytes']) {
                    throw new StaleSnapshot();
                }
            } catch (StaleSnapshot) {
                $this->jobs->change($id, 'stale', 'source_changed');
                return;
            }
            if ($external) {
                // Persist the fee-bearing attempt before the request. A crashed attempt requires explicit retry consent.
                $this->jobs->change($id, 'processing');
            }
            try {
                $drafts = $this->recommendations->draft($page['rows'], $profile['definition']['channel'], $job['mode']);
                $this->jobs->savePage($job, $drafts, $page['cursor'], $scanned, $complete);
            } catch (\Throwable) {
                $this->jobs->change($id, 'failed', $external ? 'provider_batch_failed' : 'local_batch_failed');
            }
        });
        return $this->summary($this->jobs->get($id) + $job);
    }

    private function current(array $profile, array $job): array
    {
        if (!$this->isExpected($profile, $job)) {
            throw new StaleSnapshot();
        }
        try {
            $store = $this->stores->getStore((int)$profile['definition']['store_id']);
            $run = $this->profiles->run((int)$job['run_id']);
        } catch (LocalizedException) {
            throw new StaleSnapshot();
        }
        if (!$store->getIsActive() || $run['status'] !== 'published' || (int)$run['revision'] !== (int)$job['revision']
            || ($run['summary']['offers_hash'] ?? null) !== $job['checkpoint']['hash']
            || ($run['summary']['feed_hash'] ?? null) !== $job['checkpoint']['feed_hash']
            || ($run['summary']['full_at'] ?? 0) < time() - self::FRESH_SECONDS) {
            throw new StaleSnapshot();
        }
        return $run;
    }

    private function reviewSource(array $profile, array $job, int $profileId): void
    {
        try {
            $run = $this->current($profile, $job);
        } catch (StaleSnapshot) {
            throw new LocalizedException(__('The source publication changed or expired. Rebuild and verify the feed before reviewing copy.'));
        }
        if ($this->reviewRevision($job) === (int)$job['revision']) {
            $this->verified($profileId);
        } elseif (!$this->snapshot->intact($run)) {
            throw new LocalizedException(__('The source publication failed its artifact checks. Restore or regenerate it before reviewing copy.'));
        }
    }

    private function verified(int $profileId): array
    {
        $report = $this->pilot->run($profileId);
        if (($report['status'] ?? null) !== 'ready') {
            throw new LocalizedException(__('Verify the current publication with kramkit:feed:pilot before optimizing copy.'));
        }
        return $report;
    }

    private function isExpected(array $profile, array $job): bool
    {
        return (int)$profile['revision'] === $this->reviewRevision($job) && (int)$profile['published_id'] === (int)$job['run_id'];
    }

    private function reviewRevision(array $job): int
    {
        return (int)($job['checkpoint']['review_revision'] ?? $job['revision']);
    }

    private function summary(array $job): array
    {
        return [
            'job_id' => (int)$job['id'], 'profile_id' => (int)$job['profile_id'], 'revision' => (int)$job['revision'],
            'published_run_id' => (int)$job['run_id'], 'mode' => $job['mode'], 'state' => $job['state'],
            'review_revision' => $this->reviewRevision($job),
            'scanned' => (int)$job['scanned'], 'target_offers' => $job['checkpoint']['target'],
            'issue' => $job['issue'], 'updated_at' => $job['updated_at'],
        ];
    }

    private function validateSkus(array $skus): void
    {
        if (!$skus || count($skus) > self::MAX_REVIEW_SKUS || count($skus) !== count(array_unique($skus, SORT_STRING))) {
            throw new LocalizedException(__('List between 1 and 500 different exact SKUs for review.'));
        }
        foreach ($skus as $sku) {
            if (!is_string($sku) || !Supplement::validSku($sku)) {
                throw new LocalizedException(__('List valid exact SKUs for review.'));
            }
        }
    }

    private function authorizeOpenAi(bool $consent): void
    {
        if (!$consent || !$this->openAiEnabled()) {
            throw new LocalizedException(__('Enable OpenAI optimization and explicitly add --send-to-openai. API fees may apply.'));
        }
    }

    private function openAiEnabled(): bool
    {
        return getenv('KRAMKIT_FEED_OPTIMIZATION_OPENAI') === '1';
    }

    private function locked(int $job, callable $action, bool $required = true): mixed
    {
        $key = 'kramkit_feed_optimization_' . $job;
        if (!$this->locks->lock($key, 0)) {
            if (!$required) {
                return null;
            }
            throw new LocalizedException(__('The optimization job is busy. Try again after its current operation finishes.'));
        }
        try {
            return $action();
        } finally {
            $this->locks->unlock($key);
        }
    }
}
