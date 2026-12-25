<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Classification;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;

class Workflow
{
    public const MAX_LOCAL = 250;
    public const DEFAULT_LOCAL = 25;
    private const MAX_OFFER_LINE = 262144;
    private const OFFER_FIELDS = [
        'id' => true, 'google_product_category' => true, 'title' => true, 'product_type' => true,
        'brand' => true, 'description' => true,
    ];

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly Taxonomy $taxonomy,
        private readonly Reranker $reranker
    ) {
    }

    public function run(int $id, string $taxonomy, string $file, int $limit, bool $ai, string $cursor = ''): array
    {
        $max = $ai ? Reranker::MAX_ITEMS : self::MAX_LOCAL;
        if ($limit < 1 || $limit > $max) {
            throw new LocalizedException(__('Choose a category suggestion limit from 1 to %1.', $max));
        }
        $path = $this->outputPath($file);
        $list = $this->taxonomy->load($taxonomy);
        if ($ai) {
            $this->reranker->assertConfigured();
        }

        $digest = $list['sha256'];
        [$published, $run, $offers, $next] = $this->profiles->locked($id, function (array $profile) use ($id, $limit, $cursor, $digest): array {
            $published = (int)$profile['published_id'];
            if ($published < 1) {
                throw new LocalizedException(__('Publish this profile before drafting category suggestions.'));
            }
            $run = $this->profiles->run($published);
            $definition = $profile['definition'];
            if ((int)$run['profile_id'] !== $id
                || (int)($run['summary']['store_id'] ?? 0) !== (int)$definition['store_id']
                || ($run['summary']['channel'] ?? null) !== $definition['channel']
                || ($run['summary']['format'] ?? null) !== $definition['format']
                || !$this->artifacts->intact($run)
            ) {
                throw new LocalizedException(__('The current publication could not be verified.'));
            }
            $prefix = $published . '.' . $digest . '.';
            $offset = 0;
            if ($cursor !== '') {
                if (!str_starts_with($cursor, $prefix) || !preg_match('/\A[1-9]\d{0,17}\z/', substr($cursor, strlen($prefix)))) {
                    throw new LocalizedException(__('Use a cursor from this publication and taxonomy, or restart without a cursor.'));
                }
                $offset = (int)substr($cursor, strlen($prefix));
            }
            [$rows, $next] = $this->readOffers($published, $limit, $offset);
            return [$profile, $run, $rows, $next === null ? null : $prefix . $next];
        });

        $matcher = new Matcher($list['categories']);
        $counts = ['already_categorized' => 0, 'invalid_sku' => 0, 'insufficient_evidence' => 0,
            'ambiguous' => 0, 'matched' => 0, 'ai_considered' => 0, 'ai_matched' => 0];
        $counts['unrecognized_category'] = 0;
        $paths = [];
        foreach ($list['categories'] as $parts) {
            $paths[implode('>', $parts)] = true;
        }
        $seen = $rows = $shortlists = $queued = $unknown = [];
        foreach ($offers as $offer) {
            $sku = $offer['id'] ?? '';
            if (!is_string($sku) || !Supplement::validSku($sku)) {
                ++$counts['invalid_sku'];
                continue;
            }
            // Prefix the key so numeric SKUs keep their exact value in the CSV.
            if (isset($seen['sku:' . $sku])) {
                throw new LocalizedException(__('The current publication repeats an offer ID.'));
            }
            $seen['sku:' . $sku] = true;
            $category = trim((string)($offer['google_product_category'] ?? ''));
            if (!Fields::isBlank($category)) {
                ++$counts['already_categorized'];
                $label = implode('>', array_map('trim', explode('>', $category)));
                if (!isset($list['categories'][$category]) && !isset($paths[$label])) {
                    ++$counts['unrecognized_category'];
                    if (count($unknown) < 12) {
                        $unknown[] = $sku;
                    }
                }
                continue;
            }
            $match = $matcher->match($offer);
            ++$counts[$match['status']];
            if (isset($match['id'])) {
                $rows[] = [$sku, $match['id']];
            } elseif ($ai && isset($match['shortlist'])) {
                $queued[] = $sku;
                $shortlists[] = $match['shortlist'];
            }
        }
        if ($shortlists) {
            $counts['ai_considered'] = count($shortlists);
            foreach ($this->reranker->choose($shortlists) as $index => $category) {
                if ($category !== null) {
                    ++$counts['ai_matched'];
                    $rows[] = [$queued[$index], $category];
                }
            }
        }

        $revision = (int)$published['revision'];
        $runId = (int)$run['id'];
        $channel = $published['definition']['channel'];
        $csv = $this->csv($rows, $channel);
        $this->profiles->locked($id, function (array $current) use ($runId, $path, $csv): void {
            if ((int)$current['published_id'] !== $runId) {
                throw new LocalizedException(__('The publication changed while categorizing offers. Run the command again.'));
            }
            $this->write($path, $csv);
        }, $revision);
        return [
            'profile_id' => $id,
            'revision' => $revision,
            'published_run_id' => $runId,
            'published_revision' => (int)$run['revision'],
            'taxonomy_sha256' => $list['sha256'],
            'offers_reviewed' => count($offers),
            'next_cursor' => $next,
            'unrecognized_category_skus' => $unknown,
            'suggestions' => count($rows),
            'counts' => $counts,
            'file' => $path,
        ];
    }

    private function readOffers(int $runId, int $limit, int $offset): array
    {
        $stream = @fopen($this->artifacts->path($runId, 'offers.jsonl'), 'rb');
        if (!$stream) {
            throw new LocalizedException(__('Open the verified publication snapshot before drafting category suggestions.'));
        }
        $offers = [];
        try {
            if ($offset && (fseek($stream, $offset - 1) !== 0 || fgetc($stream) !== "\n")) {
                throw new LocalizedException(__('The cursor does not point to an offer boundary.'));
            }
            while (count($offers) < $limit && ($line = fgets($stream, self::MAX_OFFER_LINE + 2)) !== false) {
                $offer = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (strlen($line) > self::MAX_OFFER_LINE || !is_array($offer)) {
                    throw new LocalizedException(__('The publication contains an invalid category suggestion source row.'));
                }
                $offers[] = array_intersect_key($offer, self::OFFER_FIELDS);
            }
            $position = ftell($stream);
            $hasNext = fgetc($stream) !== false;
            if (($offset && !$offers) || $position === false || (!$hasNext && !feof($stream))) {
                throw new LocalizedException(__('The publication snapshot could not be read completely.'));
            }
        } finally {
            fclose($stream);
        }
        return [$offers, $hasNext ? $position : null];
    }

    private function outputPath(string $path): string
    {
        if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new LocalizedException(__('Supply a new local path for the review CSV.'));
        }
        $directory = realpath(dirname($path));
        $name = basename($path);
        if ($directory === false || !is_dir($directory) || !is_writable($directory)
            || in_array($name, ['', '.', '..'], true)
        ) {
            throw new LocalizedException(__('Choose a new, writable local path for the review CSV.'));
        }
        $module = realpath(dirname(__DIR__, 2));
        if ($directory === $module || ($module !== false && str_starts_with($directory, $module . DIRECTORY_SEPARATOR))) {
            throw new LocalizedException(__('Save the review CSV outside the extension directory.'));
        }
        $result = $directory . DIRECTORY_SEPARATOR . $name;
        if (file_exists($result) || is_link($result)) {
            throw new LocalizedException(__('Choose a review CSV path that does not already exist.'));
        }
        return $result;
    }

    private function csv(array $rows, string $channel): string
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            $this->artifacts->csv($stream, ['sku', 'google_product_category']);
            foreach ($rows as $row) {
                $this->artifacts->csv($stream, $row);
            }
            rewind($stream);
            $csv = stream_get_contents($stream, Supplement::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        Supplement::normalize(['supplement_data' => $csv, 'channel' => $channel]);
        return $csv;
    }

    private function write(string $path, string $csv): void
    {
        $previous = umask(0077);
        try {
            $stream = @fopen($path, 'xb');
        } finally {
            umask($previous);
        }
        if (!$stream) {
            throw new LocalizedException(__('Choose a new, writable local path for the review CSV.'));
        }
        $complete = false;
        try {
            $complete = fwrite($stream, $csv) === strlen($csv) && fflush($stream);
        } finally {
            $closed = fclose($stream);
            if (!$complete || !$closed) {
                unlink($path);
            }
        }
        if (!$complete || !$closed) {
            throw new LocalizedException(__('The complete review CSV could not be written.'));
        }
    }
}
