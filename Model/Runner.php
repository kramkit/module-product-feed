<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use KramKit\ProductFeed\Model\Catalog\Reader;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Publication\Buffer;
use KramKit\ProductFeed\Model\Publication\Comparison;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Runner
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Definition $definition,
        private readonly Reader $reader,
        private readonly Refresh\Reader $inventory,
        private readonly Analysis $analysis,
        private readonly Artifacts $files,
        private readonly ResolverInterface $locale,
        private readonly StoreManagerInterface $stores,
        private readonly Monitor $monitor,
        private readonly LoggerInterface $logger,
        private readonly Attribution\Links $links,
        private readonly Marketplace\Allocation $allocation,
        private readonly Listing\References $references,
        private readonly Publication\Control $control
    ) {
    }

    public function preview(array $input, string $sku = ''): array
    {
        $sku = trim($sku);
        if (mb_strlen($sku) > 64 || !mb_check_encoding($sku, 'UTF-8')) {
            throw new LocalizedException(__('Check the preview SKU.'));
        }
        $result = $this->scan($this->profiles->validate($input), null, false, $sku);
        $result['sku'] = $sku;
        if ($sku !== '' && !$result['counts']['scanned']) {
            $result['reason'] = (string)__('No enabled product with this SKU is assigned to this website.');
        }
        return $result;
    }

    public function compareTemplates(array $input, string $sku = ''): array
    {
        if (is_string($input['name'] ?? '') && trim($input['name'] ?? '') === '') {
            $input['name'] = (string)__('Unsaved comparison');
        }
        $d = $this->profiles->validate($input);
        $sku = trim($sku);
        if (mb_strlen($sku) > 64 || !mb_check_encoding($sku, 'UTF-8')) {
            throw new LocalizedException(__('Check the preview SKU.'));
        }
        return $this->scan($d, null, false, $sku, compare: true);
    }

    public function execute(int $id, ?string $mode = null, bool $strict = false): ?array
    {
        return $this->work($id, $mode, $strict, false);
    }

    public function decide(int $id, int $revision, int $target, bool $approve): array
    {
        $this->profiles->decide($id, $revision, $target, $approve);
        $run = $this->profiles->run($target);
        $this->monitor->completed($this->profiles->get($id), $run);
        return $run;
    }

    public function refresh(int $id, bool $scheduled = false): array
    {
        return $this->work($id, 'refresh', false, $scheduled) ?? ['status' => 'skipped'];
    }

    private function refreshCheck(array $profile, bool $scheduled): string
    {
        $d = $profile['definition'];
        if (empty($d['refresh_minutes']) || !$profile['published_id']) {
            return (string)__('Enable fast refresh and publish a full feed first.');
        }
        $base = $this->profiles->run((int)$profile['published_id']);
        if ((int)$base['revision'] !== (int)$profile['revision'] || ($base['summary']['full_at'] ?? 0) < time() - 86400
            || !$this->inventory->supports($d)) {
            return (string)__('This revision requires a compatible, full publication within the past 24 hours.');
        }
        if ($profile['queued'] || ($profile['next_run'] && $profile['next_run'] <= gmdate('Y-m-d H:i:s'))
            || ($scheduled && !$profile['next_run'])) {
            return (string)__('Full generation has priority or the schedule is paused.');
        }
        foreach ($this->profiles->history((int)$profile['id']) as $prior) {
            if ($prior['status'] === 'running' || ((int)$prior['id'] > (int)$base['id'] && $prior['mode'] === 'generate')) {
                return (string)__('Resolve the pending or newer full generation before refreshing.');
            }
            if ($scheduled && $prior['mode'] !== 'audit'
                && $prior['started_at'] > gmdate('Y-m-d H:i:s', time() - 115)) {
                return (string)__('The refresh interval has not elapsed.');
            }
        }
        return '';
    }

    private function work(int $id, ?string $mode, bool $strict, bool $scheduled): ?array
    {
        return $this->profiles->locked($id, function (array $profile) use ($id, $mode, $strict, $scheduled) {
            if ($mode === 'refresh' && ($reason = $this->refreshCheck($profile, $scheduled)) !== '') {
                return ['status' => 'skipped', 'reason' => $reason];
            }
            $started = $this->profiles->begin($profile, $mode, $strict || !empty($profile['definition']['strict']));
            if (!$started) {
                return null;
            }
            [$run, $operation, $strict, $resume] = $started;
            try {
                $this->control->checkpoint($id, $run, 'preparing');
                $this->files->remove($run, false, $resume);
                $d = $this->profiles->validate($profile['definition']);
                $previous = $profile['published_id'] ? $this->profiles->run((int)$profile['published_id']) : null;
                $fast = $operation === 'refresh';
                if ($fast && (!$previous || (int)$previous['revision'] !== (int)$profile['revision']
                    || ($previous['summary']['full_at'] ?? 0) < time() - 86400 || !$this->files->intact($previous))) {
                    throw new LocalizedException(__('Fast refresh requires a recent, verified full publication.'));
                }
                $summary = $this->scan($d, $run, $operation !== 'audit', '', $previous, $strict, $fast, profileId: $id);
                $summary['full_at'] = $fast ? $previous['summary']['full_at'] : time();
                $summary['base_id'] = (int)$profile['published_id'];
                $this->files->clearBuffer($run);
                $status = match (true) {
                    $operation === 'audit' => 'audited',
                    $summary['reason'] !== '' => 'blocked',
                    $fast && $summary['comparison']['unchanged'] === $summary['comparison']['previous'] => 'unchanged',
                    (bool)$d['review_required'] => 'review',
                    default => 'published',
                };
                if (in_array($status, ['blocked', 'unchanged'], true)) {
                    unset($summary['feed_hash'], $summary['offers_hash']);
                    $this->files->remove($run, true);
                }
                $this->profiles->finish($id, $run, $status, $summary);
            } catch (Publication\Stopped) {
                $this->profiles->finish($id, $run, 'stopped', ['reason' => (string)__('Stopped by operator request.')]);
                $this->files->remove($run);
            } catch (\Throwable $e) {
                $this->logger->error('Product feed run failed.', ['run' => $run, 'exception' => $e]);
                $reason = $e instanceof LocalizedException ? $e->getMessage()
                    : (string)__('Generation failed. Review the Magento log for run %1.', $run);
                $this->profiles->finish($id, $run, 'failed', ['reason' => $reason]);
                $this->files->remove($run);
            } finally {
                try {
                    $this->profiles->prune($id);
                } catch (\Throwable $e) {
                    $this->logger->error('Cannot expire product feed history.', ['profile' => $id, 'exception' => $e]);
                }
            }
            $completed = $this->profiles->run($run);
            if ($completed['status'] !== 'unchanged') {
                $this->monitor->completed($profile, $completed);
            }
            return $completed;
        });
    }

    private function scan(
        array $d,
        ?int $run,
        bool $generate,
        string $sku = '',
        ?array $previous = null,
        bool $strict = false,
        bool $fast = false,
        bool $compare = false,
        int $profileId = 0
    ): array {
        $report = $feed = $writer = $changes = $offers = null;
        $storeId = $d['store_id'];
        $originalStore = $this->stores->getStore();
        $this->locale->emulate($storeId);
        try {
            $this->stores->setCurrentStore($storeId);
            $tag = $run === null ? null : $this->links->forProfile($profileId, $d);
            if ($run !== null && !empty($d['attribution_enabled']) && $tag === null) {
                throw new LocalizedException(__('Configure HTTPS and click attribution for this store before publishing.'));
            }
            $listing = str_ends_with($d['channel'], '_listing');
            $source = $this->references->source($d, $profileId);
            $analysisSettings = $d + ['_link_decorator' => $tag, '_allocation' => $this->allocation->forProfile($d)];
            $codes = $this->definition->attributes($d);
            if ($run === null) {
                $items = [];
                $preview = $this->analysis->inspect(
                    $this->references->rows(
                        $this->reader->rows($storeId, $codes, 50, $sku, 0, $d['gallery_limit'], $listing,
                            (int)($d['image_max_edge'] ?? 0)), $source, $storeId
                    ),
                    $analysisSettings,
                    static function (array $item) use (&$items, $compare, $d): void {
                        if ($compare && count($items) < 12 && in_array($item['status'], ['eligible', 'rejected'], true)) {
                            $items[] = $item + ['website_stock' => $d['mapping']['availability'] === ''];
                        }
                    },
                    true,
                    $sku !== ''
                );
                if ($compare) {
                    $confirm = !$d['condition_confirmed'] && in_array('=new', explode('|', $d['mapping']['condition']), true);
                    return Channel\Library::compare($items, $confirm) + ['scanned' => $preview['counts']['scanned']];
                }
                $preview['output'] = $this->sample($d, $preview);
                return $preview;
            }
            $report = $this->files->create($run, 'report.csv');
            $this->files->csv($report, ['product_id', 'sku', 'status', 'severity', 'code', 'field', 'message']);
            $buffer = new Buffer($this->files->path($run, 'buffer.db'));
            if (!$fast) {
                $buffer->extract(fn(int $after) => $this->control->track(
                    $this->reader->rows($storeId, $codes, 200, '', $after, $d['gallery_limit'], $listing || $tag !== null,
                        (int)($d['image_max_edge'] ?? 0)),
                    $profileId, $run, 'extracting'
                ));
            }
            $total = $fast ? (int)$previous['summary']['counts']['eligible']
                : (int)$buffer->database()->query('SELECT COUNT(*) FROM batch')->fetchColumn();
            $this->control->checkpoint($profileId, $run, 'comparing', 0, $total);
            $changes = $this->files->create($run, 'changes.csv');
            $comparison = new Comparison($buffer->database(), $this->files, $changes, $d, $previous);
            $type = 'feed.' . $d['format'];
            if ($generate) {
                $offers = $this->files->create($run, 'offers.jsonl');
                $feed = $this->files->create($run, $type);
                $writer = new Writer();
                /** @var \Magento\Store\Model\Store $store */
                $store = $this->stores->getStore($storeId);
                $writer->open($feed, $d['channel'], $d['format'], $d['name'], $store->getBaseUrl(), $d['layout']);
            }
            $fields = Layout::resolve($d['channel'], $d['format'], $d['layout'])['fields'];
            $processed = 0;
            $this->control->checkpoint($profileId, $run, 'processing', 0, $total);
            $consume = function (array $item) use (
                $writer, $report, $offers, $comparison, $d, $fields, &$processed, $profileId, $run, $total
            ): void {
                if (++$processed % 500 === 0) {
                    $this->control->checkpoint($profileId, $run, 'processing', $processed, $total);
                }
                $this->files->report($report, $item);
                if ($item['status'] !== 'eligible') {
                    return;
                }
                $audited = $item['audited'] ?? null;
                $row = $writer ? $writer->write($audited ?? $item['row'])
                    : ($audited?->output($d['channel'], $d['format'], $d['layout'])
                        ?? array_intersect_key(Fields::forOutput($item['row'], $d['channel']), $fields));
                if ($d['refresh_minutes']) {
                    $row['_entity_id'] = (string)$item['entity_id'];
                }
                $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                $comparison->observe($row, $line);
                if ($writer) {
                    if (fwrite($offers, $line) !== strlen($line)) {
                        throw new LocalizedException(__('Could not write the comparison snapshot.'));
                    }
                }
            };
            $summary = $fast
                ? $this->refreshed($d, $previous, $consume)
                : $this->analysis->inspect($this->references->rows($buffer->rows(), $source, $storeId),
                    $analysisSettings, $consume, buffer: $buffer);
            if ($source !== null) {
                $summary['listing_source'] = Listing\References::binding($source);
            }
            $summary = $comparison->finish($summary, $strict);
            $summary += ['channel' => $d['channel'], 'store_id' => $storeId, 'strict' => $strict];
            if (isset($fields['condition']) && !$d['condition_confirmed']
                && in_array('=new', explode('|', $d['mapping']['condition']), true)) {
                $summary['reason'] = trim($summary['reason'] . ' ' . __('Confirm that the new condition fallback is accurate.'));
            }
            $writer?->close();
            foreach ([$report, $feed, $offers, $changes] as $stream) {
                if ($stream && (!fflush($stream) || !fclose($stream))) {
                    throw new LocalizedException(__('The export file could not be completed.'));
                }
            }
            if ($generate && $summary['reason'] === '') {
                $path = $this->files->path($run, $type);
                $count = $summary['counts']['eligible'];
                $verify = fn(int $done) => $this->control->checkpoint($profileId, $run, 'verifying', $done, $count);
                $verify(0);
                (new Verifier())->verify($path, $d['channel'], $d['format'], $count, $d['layout'], $verify);
                $verify($count);
                $summary['feed_hash'] = hash_file('sha256', $path);
                $summary['offers_hash'] = hash_file('sha256', $this->files->path($run, 'offers.jsonl'));
                if (!$summary['feed_hash'] || !$summary['offers_hash']) {
                    throw new LocalizedException(__('Could not verify the completed publication.'));
                }
            }
            return $summary;
        } finally {
            foreach ([$report, $feed, $offers, $changes] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $this->stores->setCurrentStore($originalStore);
            $this->locale->revert();
        }
    }

    private function refreshed(array $d, array $base, callable $consume): array
    {
        $counts = array_fill_keys(['scanned', 'filtered', 'parents', 'rejected', 'eligible', 'warnings', 'errors',
            'variants', 'in_stock', 'out_of_stock'], 0);
        $quality = new Publication\Quality($d);
        $codes = $examples = [];
        foreach ($this->inventory->rows($d, $base) as $item) {
            ++$counts['scanned'];
            ++$counts[$item['status']];
            if ($item['status'] === 'eligible') {
                $row = $item['row'];
                if (!isset($row['price'], $row['availability']) || !in_array($row['availability'], ['in_stock', 'out_of_stock'], true)
                    || Fields::invalidReason('price', $d['channel'], $row)
                    || Fields::invalidReason('sale_price', $d['channel'], $row)) {
                    throw new LocalizedException(__('The updated price or availability is invalid. Run a full audit.'));
                }
                ++$counts[$row['availability']];
                $counts['variants'] += (int)!empty($row['item_group_id']);
                $quality->observe($row, []);
            }
            foreach ($item['issues'] as $issue) {
                $code = $issue['code'];
                $codes[$code] = 1 + ($codes[$code] ?? 0);
                $examples[$code] ??= $issue + ['sku' => $item['sku'], 'entity_id' => $item['entity_id']];
                if ($issue['severity'] !== 'info') {
                    ++$counts[$issue['severity'] . 's'];
                }
            }
            $consume($item);
        }
        if ($counts['scanned'] !== (int)$base['summary']['counts']['eligible']) {
            throw new LocalizedException(__('The price refresh did not cover every prior offer.'));
        }
        return $quality->finish(compact('counts', 'codes', 'examples') + [
            'format' => $d['format'], 'reason' => '', 'coverage' => $counts['eligible'] ? 100 : 0,
            'samples' => [], 'axes' => [],
            'campaign_assignment' => $base['summary']['campaign_assignment'] ?? [],
        ]);
    }

    private function sample(array $d, array $preview): string
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            $writer = new Writer();
            /** @var \Magento\Store\Model\Store $store */
            $store = $this->stores->getStore($d['store_id']);
            $writer->open($stream, $d['channel'], $d['format'], $d['name'], $store->getBaseUrl(), $d['layout']);
            $count = 0;
            foreach ($preview['samples'] as $item) {
                if ($item['status'] === 'eligible') {
                    $writer->write($item['row']);
                    if (++$count === 3) {
                        break;
                    }
                }
            }
            $writer->close();
            rewind($stream);
            return $count ? (string)stream_get_contents($stream) : '';
        } finally {
            fclose($stream);
        }
    }
}
