<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use KramKit\ProductFeed\Model\Catalog\Reader;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class Profiles
{
    private const PROFILE = 'kramkit_feed_profile';
    private const REVISION = 'kramkit_feed_revision';
    private const RUN = 'kramkit_feed_run';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly Definition $definition,
        private readonly Reader $reader,
        private readonly LockManagerInterface $locks,
        private readonly Artifacts $files,
        private readonly Refresh\Reader $inventory
    ) {
    }

    public function options(): array
    {
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            if ($store->getIsActive()) {
                $stores[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
            }
        }
        return $stores;
    }

    public function validate(array $definition): array
    {
        $d = $this->definition->validate($definition, $this->options(), $this->reader->attributeOptions());
        if ($d['refresh_minutes'] && !$this->inventory->supports($d)) {
            throw new LocalizedException(__('Fast refresh requires a compatible layout, all stock states, native availability and no custom rules, price or category filters.'));
        }
        return $d;
    }

    public function all(): array
    {
        return array_map($this->unpack(...), $this->db()->fetchAll($this->listingQuery()));
    }

    public function page(int $page, int $pageSize): array
    {
        if ($page < 1 || $page > 1000000 || $pageSize < 1 || $pageSize > 100) {
            throw new LocalizedException(__('Choose a positive page and between 1 and 100 profiles.'));
        }
        $query = $this->listingQuery()->limitPage($page, $pageSize);
        return [
            'items' => array_map($this->unpack(...), $this->db()->fetchAll($query)),
            'total' => (int)$this->db()->fetchOne($this->db()->select()->from($this->table(self::PROFILE), 'COUNT(*)')),
        ];
    }

    private function listingQuery(): \Magento\Framework\DB\Select
    {
        return $this->db()->select()->from($this->table(self::PROFILE), [
            'id', 'revision', 'queued', 'next_run', 'published_id', 'access_hash',
            'definition' => new \Zend_Db_Expr("JSON_REMOVE(definition, '$.supplement_data', '$.supplement_copy_data', '$.listing_data')"),
        ])->order('id DESC');
    }

    public function get(int $id): array
    {
        $row = $this->db()->fetchRow($this->db()->select()->from($this->table(self::PROFILE))->where('id = ?', $id));
        if (!$row) {
            throw new LocalizedException(__('Feed profile not found.'));
        }
        return $this->unpack($row);
    }

    private function unpack(array $row): array
    {
        $row['definition'] = json_decode($row['definition'], true, 32, JSON_THROW_ON_ERROR);
        $row['has_url'] = !empty($row['access_hash']);
        unset($row['access_hash']);
        return $row;
    }

    public function save(array $input, int $id = 0, int $revision = 0): int
    {
        if ($id) {
            return $this->revise($id, $revision, static function (array $old) use ($input): array {
                if (!array_key_exists('supplement_copy_data', $input)
                    && (int)($input['store_id'] ?? 0) === (int)$old['definition']['store_id']
                    && is_string($input['channel'] ?? 'google')
                    && trim($input['channel'] ?? 'google') === $old['definition']['channel']) {
                    $input['supplement_copy_data'] = $old['definition']['supplement_copy_data'] ?? '';
                }
                return $input;
            });
        }
        return $this->persist(0, 0, null, static fn() => $input);
    }

    /** Apply a revision-dependent change and its associated review decisions atomically. */
    public function revise(int $id, int $revision, callable $change): int
    {
        return $this->locked($id, fn(array $old): int => $this->persist($id, $revision, $old, $change), $revision);
    }

    private function persist(int $id, int $revision, ?array $old, callable $change): int
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $d = $this->validate($change($old));
            $values = [
                'definition' => json_encode($d, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'revision' => $revision + 1, 'queued' => null, 'next_run' => $this->nextRun($d),
            ];
            if ($old) {
                foreach (['store_id', 'channel', 'format'] as $key) {
                    if ($d[$key] !== $old['definition'][$key]) {
                        $values['published_id'] = $values['access_hash'] = null;
                        break;
                    }
                }
                if (!$this->versions($id)) {
                    $this->record($id, $revision, json_encode($old['definition'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
                $this->update($id, $values);
            } else {
                $db->insert($this->table(self::PROFILE), $values);
                $id = (int)$db->lastInsertId();
            }
            $this->record($id, $values['revision'], $values['definition']);
            $db->commit();
            return $id;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function record(int $id, int $revision, string $definition): void
    {
        $this->db()->insert($this->table(self::REVISION), [
            'profile_id' => $id, 'revision' => $revision, 'definition' => $definition,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function versions(int $id): array
    {
        return $this->db()->fetchAll($this->db()->select()->from($this->table(self::REVISION), ['revision','created_at'])
            ->where('profile_id = ?', $id)->order('revision DESC')->limit(50));
    }

    public function restore(int $id, int $revision, int $version): void
    {
        $json = $this->db()->fetchOne($this->db()->select()->from($this->table(self::REVISION), 'definition')
            ->where('profile_id = ?', $id)->where('revision = ?', $version));
        if (!$json) {
            throw new LocalizedException(__('The selected revision was not found.'));
        }
        $this->save(json_decode($json, true, 32, JSON_THROW_ON_ERROR) + ['supplement_copy_data' => ''], $id, $revision);
    }

    public function rollback(int $id, int $revision, int $target, ?int $expected = null): void
    {
        $this->locked($id, function (array $profile) use ($id, $target, $expected): void {
            $run = $this->run($target);
            if (($expected !== null && (int)$profile['published_id'] !== $expected)
                || (int)$run['profile_id'] !== $id || !$this->files->intact($run)) {
                throw new LocalizedException(__('Choose a retained, verified publication from this profile.'));
            }
            foreach (['store_id', 'channel', 'format'] as $key) {
                if (($run['summary'][$key] ?? null) !== $profile['definition'][$key]) {
                    throw new LocalizedException(__('The store view, channel and file format must match.'));
                }
            }
            foreach ($this->history($id) as $prior) {
                if ($prior['status'] === 'running') {
                    $this->finish($id, (int)$prior['id'], 'failed', ['reason' => (string)__('Superseded by rollback.')]);
                    $this->files->remove((int)$prior['id']);
                }
            }
            $this->update($id, ['published_id' => $target, 'queued' => null, 'next_run' => null]);
        }, $revision);
    }

    public function queueImports(): void
    {
        foreach ($this->all() as $profile) {
            if (!empty($profile['definition']['after_import'])) {
                $this->db()->update($this->table(self::PROFILE), ['queued' => 'audit'], [
                    'id = ?' => (int)$profile['id'], 'revision = ?' => $profile['revision'], 'queued IS NULL',
                ]);
            }
        }
    }

    public function locked(int $id, callable $action, ?int $revision = null): mixed
    {
        $key = 'kramkit_feed_' . $id;
        if (!$this->locks->lock($key, 0)) {
            throw new LocalizedException(__('This profile is busy. Try again when the current operation finishes.'));
        }
        try {
            $profile = $this->get($id);
            if ($revision !== null && (int)$profile['revision'] !== $revision) {
                throw new LocalizedException(__('The profile changed. Reload it before continuing.'));
            }
            return $action($profile);
        } finally {
            $this->locks->unlock($key);
        }
    }

    public function task(int $id, int $revision, string $action): ?string
    {
        return $this->locked($id, function ($p) use ($id, $action) {
            if ($action === 'delete') {
                foreach ($this->runIds($id) as $runId) {
                    $this->files->remove((int)$runId);
                }
                $this->db()->delete($this->table(self::PROFILE), ['id = ?' => $id]);
            } elseif ($action === 'rotate') {
                if (!$p['published_id']) {
                    throw new LocalizedException(__('Generate a feed before creating a fetch URL.'));
                }
                /** @var \Magento\Store\Model\Store $store */
                $store = $this->stores->getStore($p['definition']['store_id']);
                $base = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_LINK, true);
                if (!$store->getIsActive() || !str_starts_with($base, 'https://')) {
                    throw new LocalizedException(__('Configure an active store with a secure HTTPS base URL first.'));
                }
                $token = bin2hex(random_bytes(32));
                $this->update($id, ['access_hash' => hash('sha256', $token)]);
                return rtrim($base, '/') . '/kramkitfeedexport/file/index/?id=' . $id
                    . '&___store=' . rawurlencode((string)$store->getCode()) . '&token=' . $token;
            } elseif ($action === 'revoke') {
                $this->update($id, ['access_hash' => null]);
            } elseif (in_array($action, ['audit', 'generate'], true)) {
                if ($p['queued']) {
                    throw new LocalizedException(__('An operation is already queued for this profile.'));
                }
                $this->update($id, ['queued' => $action]);
            } else {
                throw new LocalizedException(__('Unknown profile action.'));
            }
            return null;
        }, $revision);
    }

    public function fetch(int $id, string $token, int $storeId): string
    {
        $row = $this->db()->fetchRow($this->db()->select()->from($this->table(self::PROFILE))->where('id = ?', $id));
        if (
            !$row || !$row['access_hash'] || !$row['published_id'] || strlen($token) !== 64
            || !hash_equals($row['access_hash'], hash('sha256', $token))
            || $this->unpack($row)['definition']['store_id'] !== $storeId
            || !$this->stores->getStore($storeId)->getIsActive()
        ) {
            throw new LocalizedException(__('Feed unavailable.'));
        }
        $run = $this->run((int)$row['published_id']);
        if ((int)$run['profile_id'] !== $id || $run['status'] !== 'published') {
            throw new LocalizedException(__('Feed unavailable.'));
        }
        return $this->files->download($run, 'feed');
    }

    public function due(): array
    {
        $running = $this->db()->select()->from($this->table(self::RUN), 'profile_id')->where('status = ?', 'running');
        $query = $this->db()->select()->from($this->table(self::PROFILE), 'id')
            ->where('queued IS NOT NULL OR next_run <= ?', gmdate('Y-m-d H:i:s'))
            ->orWhere('id IN (?)', $running)
            ->order(['queued DESC', 'next_run ASC', 'id ASC'])->limit(10);
        return $this->db()->fetchCol($query);
    }

    /** Must run under the profile lock. Recheck the schedule in case another worker serviced it. */
    public function begin(array $profile, ?string $mode, bool $strict = false): ?array
    {
        $id = (int)$profile['id'];
        $now = gmdate('Y-m-d H:i:s');
        $due = $profile['next_run'] && $profile['next_run'] <= $now;
        $table = $this->table(self::RUN);
        $pending = $this->db()->fetchRow($this->db()->select()->from($table)->where('profile_id = ?', $id)
            ->where('status = ?', 'running')->order('id DESC')->limit(1));
        if ($pending) {
            $prior = $this->decodeRun($pending);
            $same = (int)$prior['revision'] === (int)$profile['revision'];
            if ($same && ($mode === null || $mode === $prior['mode']) && isset($prior['summary']['strict'])
                && $prior['started_at'] >= gmdate('Y-m-d H:i:s', time() - 7200)) {
                if ($strict && !$prior['summary']['strict']) {
                    $this->db()->update($table, ['summary' => new \Zend_Db_Expr("JSON_SET(summary, '$.strict', 1)")], ['id = ?' => $prior['id']]);
                }
                return [(int)$prior['id'], $prior['mode'], $strict || $prior['summary']['strict'], true];
            }
            $this->finish($id, (int)$prior['id'], 'failed', ['reason' => (string)__('Interrupted run expired.')]);
            $this->files->remove((int)$prior['id']);
            if ($same && $mode === null && !$profile['queued']) {
                $mode = $prior['mode'];
                $strict = $strict || ($prior['summary']['strict'] ?? true);
            }
        }
        $mode ??= $profile['queued'] ?: ($due ? 'generate' : null);
        if ($mode === null) {
            return null;
        }
        if (!in_array($mode, ['audit', 'generate', 'refresh'], true)) {
            throw new LocalizedException(__('Unknown feed operation.'));
        }
        $this->db()->insert($table, [
            'profile_id' => $id, 'revision' => $profile['revision'], 'mode' => $mode,
            'status' => 'running', 'started_at' => $now, 'summary' => json_encode(['strict' => $strict]),
        ]);
        $runId = (int)$this->db()->lastInsertId();
        $changes = [];
        if ($profile['queued'] === $mode) {
            $changes['queued'] = null;
        }
        if ($mode === 'generate' && $due) {
            $changes['next_run'] = $this->nextRun($profile['definition']);
        }
        if ($changes) {
            $this->update($id, $changes);
        }
        return [$runId, $mode, $strict, false];
    }

    public function finish(int $id, int $runId, string $status, array $summary): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            // Serialize a last-moment stop request with publication, including review candidates.
            if (!in_array($status, ['failed', 'stopped'], true)) {
                $current = $db->fetchOne($db->select()->from($this->table(self::RUN), 'summary')
                    ->where('id = ?', $runId)->where('profile_id = ?', $id)->where('status = ?', 'running')->forUpdate(true));
                if ($current && !empty(json_decode($current, true, 32, JSON_THROW_ON_ERROR)['stop_requested'])) {
                    throw new Publication\Stopped();
                }
            }
            $updated = $db->update($this->table(self::RUN), [
                'status' => $status, 'finished_at' => gmdate('Y-m-d H:i:s'),
                'summary' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ], ['id = ?' => $runId, 'profile_id = ?' => $id, 'status = ?' => 'running']);
            if (!$updated) {
                throw new LocalizedException(__('The run is no longer active.'));
            }
            if ($status === 'published') {
                $this->update($id, ['published_id' => $runId]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function decide(int $id, int $revision, int $target, bool $approve): void
    {
        $this->locked($id, function (array $profile) use ($id, $target, $approve): void {
            $run = $this->run($target);
            if ((int)$run['profile_id'] !== $id || $run['status'] !== 'review') {
                throw new LocalizedException(__('Choose a pending publication from this profile.'));
            }
            $summary = $run['summary'];
            if ($approve) {
                $newer = $this->db()->fetchOne($this->db()->select()->from($this->table(self::RUN), 'id')
                    ->where('profile_id = ?', $id)->where('id > ?', $target)->where('mode <> ?', 'audit')->limit(1));
                if ($newer || (int)$profile['revision'] !== (int)$run['revision']
                    || (int)$profile['published_id'] !== (int)$summary['base_id']
                    || $summary['full_at'] < time() - 86400 || !$this->files->intact($run, true)) {
                    throw new LocalizedException(__('This review has expired or its data changed. Generate a new candidate.'));
                }
            }
            $db = $this->db();
            $db->beginTransaction();
            try {
                $summary['decision_at'] = gmdate('Y-m-d H:i:s');
                $updated = $db->update($this->table(self::RUN), [
                    'status' => $approve ? 'published' : 'declined',
                    'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                ], ['id = ?' => $target, 'status = ?' => 'review']);
                if (!$updated) {
                    throw new LocalizedException(__('The candidate has already been reviewed.'));
                }
                if ($approve) {
                    $this->update($id, ['published_id' => $target]);
                }
                $db->commit();
            } catch (\Throwable $error) {
                $db->rollBack();
                throw $error;
            }
            if (!$approve) {
                $this->files->remove($target, true);
            }
        }, $revision);
    }

    public function history(int $id, ?int $limit = null): array
    {
        $query = $this->db()->select()->from($this->table(self::RUN))->where('profile_id = ?', $id)->order('id DESC');
        if ($limit !== null) {
            $query->limit(max(1, min(100, $limit)));
        }
        return array_map($this->decodeRun(...), $this->db()->fetchAll($query));
    }

    public function run(int $id): array
    {
        $row = $this->db()->fetchRow($this->db()->select()->from($this->table(self::RUN))->where('id = ?', $id));
        if (!$row) {
            throw new LocalizedException(__('Run not found.'));
        }
        return $this->decodeRun($row);
    }

    public function prune(int $id): void
    {
        $published = (int)$this->get($id)['published_id'];
        $good = $this->db()->fetchCol($this->db()->select()->from($this->table(self::RUN), 'id')
            ->where('profile_id = ?', $id)->where('status = ?', 'published')->order('id DESC')->limit(3));
        $good[] = $this->db()->fetchOne($this->db()->select()->from($this->table(self::RUN), 'id')
            ->where('profile_id = ?', $id)->where('mode <> ?', 'refresh')->where('status <> ?', 'failed')
            ->order('id DESC')->limit(1));
        foreach (array_slice($this->runIds($id), 10) as $runId) {
            if ((int)$runId !== $published && !in_array($runId, $good)) {
                $this->files->remove((int)$runId);
                $this->db()->delete($this->table(self::RUN), ['id = ?' => $runId]);
            }
        }
    }

    private function runIds(int $id): array
    {
        return $this->db()->fetchCol(
            $this->db()->select()->from($this->table(self::RUN), 'id')->where('profile_id = ?', $id)->order('id DESC')
        );
    }

    private function decodeRun(array $row): array
    {
        $row['summary'] = json_decode($row['summary'] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
        return $row;
    }

    private function nextRun(array $definition): ?string
    {
        return Publication\Schedule::next($definition, time());
    }

    private function update(int $id, array $values): void
    {
        $this->db()->update($this->table(self::PROFILE), $values, ['id = ?' => $id]);
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /** @return AdapterInterface&\Zend_Db_Adapter_Abstract */
    private function db(): AdapterInterface
    {
        /** @var AdapterInterface&\Zend_Db_Adapter_Abstract $connection */
        $connection = $this->resource->getConnection();
        return $connection;
    }
}
