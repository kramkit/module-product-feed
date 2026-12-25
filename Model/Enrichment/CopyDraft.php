<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Enrichment;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\Exception\LocalizedException;

class CopyDraft
{
    private const MAX_RECORD_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly Pilot $pilot,
        private readonly CopyFacts $facts,
        private readonly CopyApi $api
    ) {
    }

    public function run(int $id, array $skus, string $path, bool $sendToOpenAi): array
    {
        if (!$sendToOpenAi) {
            throw new LocalizedException(__('Add --send-to-openai to authorize a request for the selected published SKUs.'));
        }
        $this->validateSkus($skus);
        $path = $this->destination($path);
        [$revision, $run, $channel, $rows] = $this->profiles->locked($id, function (array $profile) use ($id, $skus): array {
            if (($this->pilot->run($id)['status'] ?? null) !== 'ready') {
                throw new LocalizedException(__('Verify the selected publication with kramkit:feed:pilot before drafting copy.'));
            }
            $definition = $profile['definition'];
            $channel = $definition['channel'];
            $columns = Layout::resolve($channel, $definition['format'], $definition['layout'] ?? '')['fields'];
            if (!isset($columns['title'], $columns['description'])) {
                throw new LocalizedException(__('Publish the title and description columns before drafting copy.'));
            }
            $run = $this->profiles->run((int)$profile['published_id']);
            return [(int)$profile['revision'], (int)$run['id'], $channel, $this->offers($run, $skus)];
        });

        $facts = $this->facts->input($rows, $channel);
        $drafts = $this->facts->drafts($rows, $facts, $this->api->select($facts), $channel);
        $csv = $drafts ? $this->facts->csv($drafts, $channel) : null;
        $this->profiles->locked($id, function (array $profile) use ($run, $path, $csv): void {
            if ((int)$profile['published_id'] !== $run) {
                throw new LocalizedException(__('The selected publication changed while drafting copy. Run the command again.'));
            }
            if ($csv !== null) {
                $this->write($path, $csv);
            }
        }, $revision);

        return [
            'status' => $drafts ? 'drafted' : 'no_suggestions',
            'profile_id' => $id,
            'revision' => $revision,
            'published_run_id' => $run,
            'offers_reviewed' => count($rows),
            'suggestions' => count($drafts),
            'file' => $drafts ? $path : null,
        ];
    }

    private function validateSkus(array $skus): void
    {
        if (!array_is_list($skus) || !$skus || count($skus) > CopyApi::MAX_ITEMS) {
            throw new LocalizedException(__('Select between one and %1 exact published SKUs.', CopyApi::MAX_ITEMS));
        }
        $selected = [];
        foreach ($skus as $sku) {
            if (!is_string($sku) || !Supplement::validSku($sku) || isset($selected['sku:' . $sku])) {
                throw new LocalizedException(__('Supply each exact published SKU once.'));
            }
            $selected['sku:' . $sku] = true;
        }
    }

    private function offers(array $run, array $skus): array
    {
        $wanted = array_fill_keys(array_map(static fn(string $sku): string => 'sku:' . $sku, $skus), true);
        $stream = @fopen($this->artifacts->path((int)$run['id'], 'offers.jsonl'), 'rb');
        if ($stream === false) {
            throw new LocalizedException(__('Open the verified publication snapshot before drafting copy.'));
        }
        $rows = [];
        $digest = hash_init('sha256');
        try {
            while (($line = fgets($stream, self::MAX_RECORD_BYTES + 1)) !== false) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if (!str_ends_with($line, "\n") || !is_string($row['id'] ?? null)) {
                    throw new LocalizedException(__('The published offer snapshot contains an invalid record.'));
                }
                hash_update($digest, $line);
                $key = 'sku:' . $row['id'];
                if (isset($wanted[$key])) {
                    if (isset($rows[$key])) {
                        throw new LocalizedException(__('A selected SKU appears more than once in the publication.'));
                    }
                    $rows[$key] = $row;
                }
            }
            if (!feof($stream) || !hash_equals($run['summary']['offers_hash'], hash_final($digest))) {
                throw new LocalizedException(__('The published offer snapshot changed or could not be read.'));
            }
        } finally {
            fclose($stream);
        }
        if (count($rows) !== count($skus)) {
            throw new LocalizedException(__('Every selected SKU must appear in the current publication.'));
        }
        return array_map(static fn(string $sku): array => $rows['sku:' . $sku], $skus);
    }

    private function destination(string $path): string
    {
        if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) || str_contains($path, '://')) {
            throw new LocalizedException(__('Choose a new, writable local path for the draft CSV.'));
        }
        $directory = realpath(dirname($path));
        if ($directory === false || !is_dir($directory) || !is_writable($directory) || str_ends_with($path, DIRECTORY_SEPARATOR)) {
            throw new LocalizedException(__('Choose a new, writable local path for the draft CSV.'));
        }
        $path = $directory . DIRECTORY_SEPARATOR . basename($path);
        if (file_exists($path) || is_link($path)) {
            throw new LocalizedException(__('Choose a new, writable local path for the draft CSV.'));
        }
        return $path;
    }

    private function write(string $path, string $csv): void
    {
        $mask = umask(0077);
        try {
            $stream = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($stream === false) {
            throw new LocalizedException(__('Could not create the private draft CSV at the selected path.'));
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
            throw new LocalizedException(__('The complete draft CSV could not be written.'));
        }
    }
}
