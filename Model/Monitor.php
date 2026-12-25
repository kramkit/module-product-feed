<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use KramKit\ProductFeed\Model\Remote\Service;
use Magento\AdminNotification\Model\InboxFactory;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\LoggerInterface;

class Monitor
{
    private const HEARTBEAT = 'kramkit_feed_heartbeat';

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Service $remote,
        private readonly Artifacts $files,
        private readonly FlagManager $flags,
        private readonly InboxFactory $inbox,
        private readonly ManagerInterface $events,
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $services,
        private readonly LoggerInterface $logger,
        private readonly Notification\Email $email
    ) {
    }

    public function heartbeat(): void
    {
        $this->flags->saveFlag(self::HEARTBEAT, time());
    }

    public function completed(array $profile, array $run): void
    {
        $this->email->completed($profile, $run);
        $data = [
            'profile_id' => (int)$profile['id'], 'run_id' => (int)$run['id'],
            'status' => $run['status'], 'eligible' => (int)($run['summary']['counts']['eligible'] ?? 0),
            'errors' => (int)($run['summary']['counts']['errors'] ?? 0),
            'removed' => (int)($run['summary']['comparison']['removed'] ?? 0),
        ];
        $store = (int)$profile['definition']['store_id'];
        try {
            if (in_array($run['status'], ['failed', 'blocked'], true)) {
                $this->alert($profile, $run['status']);
            }
            $this->events->dispatch('kramkit_product_feed_completed', ['store_id' => $store] + $data);
            $publisher = 'KramKit\Webhooks\Api\EventPublisherInterface';
            if ($this->modules->isEnabled('KramKit_Webhooks') && interface_exists($publisher)) {
                $this->services->get($publisher)->publish('product_feed.completed', $store, $data);
            }
        } catch (\Throwable $error) {
            $this->logger->error('Could not notify feed subscribers.', ['exception' => $error]);
        }
    }

    public function health(?int $id = null, bool $verify = true): array
    {
        $last = (int)$this->flags->getFlagData(self::HEARTBEAT);
        $issues = [];
        foreach ($id ? [$this->profiles->get($id)] : $this->profiles->all() as $profile) {
            $key = (int)$profile['id'];
            $current = (int)$profile['published_id'];
            $published = $current ? $this->profiles->run($current) : null;
            $scheduled = $profile['next_run'] !== null;
            $problems = [];
            if ($verify && $published && isset($published['summary']['feed_hash']) && !$this->files->intact($published)) {
                $problems[] = 'damaged';
            }
            if (($scheduled || $profile['queued']) && $last < time() - 900) {
                $problems[] = 'cron_stale';
            }
            $d = $profile['definition'];
            if ($scheduled && !empty($d['refresh_minutes']) && $published
                && ((int)$published['revision'] !== (int)$profile['revision']
                    || ($published['summary']['full_at'] ?? 0) < time() - 86400)) {
                $problems[] = 'full_publication_required';
            }
            $minutes = 60 * $d['interval'] + ($d['interval_minutes'] ?? 0);
            if ($scheduled && ($profile['next_run'] < gmdate('Y-m-d H:i:s', time() - 900)
                || ($minutes > 0 && $published && $published['finished_at'] < gmdate('Y-m-d H:i:s', time() - 120 * $minutes - 900)))) {
                $problems[] = 'overdue';
            }
            $runs = $this->profiles->history($key);
            foreach ($runs as $run) {
                if ($run['mode'] === 'audit') {
                    continue;
                }
                if ($run['status'] === 'running' && $run['started_at'] < gmdate('Y-m-d H:i:s', time() - 7200)) {
                    $problems[] = 'interrupted';
                } elseif ($run['status'] === 'review' && (int)$run['revision'] === (int)$profile['revision']) {
                    $problems[] = 'approval_pending';
                } elseif (in_array($run['status'], ['blocked', 'failed'], true)) {
                    $problems[] = $run['status'];
                }
                break;
            }
            if ($verify) {
                try {
                    foreach ($this->remote->connections($key) as $connection) {
                        $status = $this->remote->status($key, $connection['name']);
                        if (in_array($status['state'], ['failed', 'invalid_feed', 'rollback_hold'], true)
                            || !empty($status['counts']['failed']) || !empty($status['counts']['unconfirmed'])) {
                            $problems[] = 'remote_attention';
                            break;
                        }
                    }
                } catch (\Magento\Framework\Exception\LocalizedException) {
                    $problems[] = 'remote_config';
                }
            }
            if ($problems) {
                $issues[$key] = $problems;
            }
        }
        return ['healthy' => !$issues, 'last_cron_utc' => $last ? gmdate('c', $last) : null, 'issues' => $issues];
    }

    public function execute(): void
    {
        $this->check();
    }

    public function check(?int $profileId = null): void
    {
        foreach ($profileId ? [$this->profiles->get($profileId)] : $this->profiles->all() as $profile) {
            $id = (int)$profile['id'];
            try {
                $issues = $this->health($id)['issues'][$id] ?? [];
                if (in_array('damaged', $issues, true)) {
                    $current = (int)$profile['published_id'];
                    foreach ($this->profiles->history($id) as $run) {
                        if ((int)$run['id'] >= $current || !$this->files->intact($run)) {
                            continue;
                        }
                        $scope = array_intersect_key($profile['definition'], array_flip(['store_id','channel','format']));
                        if (array_diff_assoc($scope, $run['summary'])) {
                            continue;
                        }
                        $this->profiles->rollback($id, (int)$profile['revision'], (int)$run['id'], $current);
                        $issues[] = 'restored_and_paused';
                        break;
                    }
                }
                foreach ($issues as $issue) {
                    $this->alert($profile, $issue);
                }
            } catch (\Throwable $error) {
                $this->logger->error('Feed health check failed.', ['profile' => $id, 'exception' => $error]);
            }
        }
    }

    /** Store Health calls probes only when the optional module is enabled. Avoid hashing large files in its scans. */
    public function inspect(object $scope): array
    {
        if ($scope->storeId !== 0 || !$this->profiles->all()) {
            return [];
        }
        $count = count($this->health(null, false)['issues']);
        $finding = 'KramKit\StoreHealth\Model\Finding';
        return [new $finding(
            'product_feed', 'catalog', $count ? 'warning' : 'pass', (string)__('Product feed publication'),
            (string)__('%1 profiles need attention.', $count),
            (string)__('Review the latest generation and cron schedule under Catalog > Product Feeds.'),
            (float)$count
        )];
    }

    private function alert(array $profile, string $issue): void
    {
        if (!($profile['definition']['alerts'] ?? 1)) {
            return;
        }
        $id = (int)$profile['id'];
        $key = 'kramkit_feed_' . $id . '_' . $issue;
        if ((int)$this->flags->getFlagData($key) > time() - 21600) {
            return;
        }
        $this->inbox->create()->addCritical(
            (string)__('Product feed %1 · %2 · %3 UTC', $id, $issue, gmdate('Y-m-d H:i')),
            (string)__('Check the run history and schedule in Catalog > Product Feeds. Event code %1.', $issue)
        );
        $this->flags->saveFlag($key, time());
    }
}
