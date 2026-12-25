<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Catalog\Reader;
use KramKit\ProductFeed\Model\Enrichment\AiTitles;
use KramKit\ProductFeed\Model\Enrichment\Suggestions;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Enrich extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly Profiles $profiles,
        private readonly Artifacts $files,
        private readonly Reader $reader,
        private readonly Suggestions $suggestions,
        private readonly AiTitles $ai
    ) {
        parent::__construct('kramkit:feed:enrich');
    }

    protected function configure(): void
    {
        $this->setDescription('Validate or import supplemental content and draft suggestions for review.')
            ->addArgument('operation', InputArgument::REQUIRED, 'check, import or suggest')
            ->addArgument('id', InputArgument::REQUIRED, 'Saved profile ID')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Local input file or new suggestion CSV path')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Supplemental input format: csv or tsv')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Supplemental join mode: fill or override')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Current profile revision required for import')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Suggest changes for one exact published SKU')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum published offers to inspect for suggestions')
            ->addOption('ai', null, InputOption::VALUE_NONE, 'Send title facts to the configured ranking provider');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $operation = $input->getArgument('operation');
            $path = (string)$input->getOption('file');
            if ($id === false || $path === '' || !in_array($operation, ['check', 'import', 'suggest'], true)) {
                throw new LocalizedException(__('Choose check, import or suggest with a profile ID and --file.'));
            }
            $result = $this->state->emulateAreaCode(
                Area::AREA_CRONTAB,
                fn(): array => $operation === 'suggest'
                    ? $this->suggest($id, $path, $input)
                    : $this->load($id, $path, $input, $operation === 'import')
            );
            $output->writeln(
                json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );
            return 0;
        } catch (LocalizedException | \JsonException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }

    private function load(int $id, string $path, InputInterface $input, bool $import): array
    {
        if ($input->getOption('ai') || $input->getOption('sku') !== null || $input->getOption('limit') !== null
            || (!$import && $input->getOption('revision') !== null)) {
            throw new LocalizedException(__('Use --ai, --sku and --limit with suggest, and --revision with import.'));
        }
        $profile = $this->profiles->get($id);
        $revision = (int)$profile['revision'];
        if ($import && (string)$input->getOption('revision') !== (string)$revision) {
            throw new LocalizedException(__('Provide the current profile revision %1 with --revision.', $revision));
        }
        $local = realpath($path);
        $stream = $local && is_file($local) ? @fopen($local, 'rb') : false;
        if (!$stream) {
            throw new LocalizedException(__('Open a readable local supplemental file.'));
        }
        try {
            $data = stream_get_contents($stream, Supplement::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($data === false || strlen($data) > Supplement::MAX_BYTES) {
            throw new LocalizedException(__('Read a supplemental file of up to 2 MiB.'));
        }
        $definition = array_replace($profile['definition'], [
            'supplement_data' => $data,
            'supplement_format' => $input->getOption('format') ?? 'csv',
            'supplement_mode' => $input->getOption('mode') ?? 'fill',
        ]);
        $count = (new Supplement($definition))->summary()['rows'];
        if ($import && $count === 0) {
            throw new LocalizedException(__('Import a file with at least one SKU. Clear the supplement in the profile to remove it.'));
        }
        if ($import) {
            $this->profiles->save($definition, $id, $revision);
        }
        return [
            'profile_id' => $id,
            'revision' => $revision + (int)$import,
            'status' => $import ? 'saved' : 'validated',
            'rows' => $count,
            'mode' => $definition['supplement_mode'],
        ];
    }

    private function suggest(int $id, string $path, InputInterface $input): array
    {
        if ($input->getOption('mode') !== null || $input->getOption('format') !== null
            || $input->getOption('revision') !== null) {
            throw new LocalizedException(__('Use --format and --mode with check or import, and --revision with import.'));
        }
        $remote = (bool)$input->getOption('ai');
        $max = $remote ? AiTitles::MAX_ITEMS : 250;
        $limit = filter_var($input->getOption('limit') ?? ($remote ? $max : 25), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $max],
        ]);
        if ($limit === false) {
            throw new LocalizedException(__('Choose a suggestion limit from 1 to %1.', $max));
        }
        $sku = (string)$input->getOption('sku');
        if ($sku !== '' && !Supplement::validSku($sku)) {
            throw new LocalizedException(__('Enter an exact SKU that can be included in a supplemental file.'));
        }
        $directory = realpath(dirname($path));
        if ($directory === false || !is_dir($directory) || !is_writable($directory)) {
            throw new LocalizedException(__('Choose a new, writable local path for the suggestion CSV.'));
        }
        $path = $directory . DIRECTORY_SEPARATOR . basename($path);
        if (file_exists($path) || is_link($path)) {
            throw new LocalizedException(__('Choose a new, writable local path for the suggestion CSV.'));
        }
        [$profile, $run, $offers] = $this->profiles->locked($id, function (array $profile) use ($id, $sku, $limit): array {
            if ((int)$profile['published_id'] < 1) {
                throw new LocalizedException(__('Publish this profile before drafting content suggestions.'));
            }
            $run = $this->profiles->run((int)$profile['published_id']);
            if ((int)$run['profile_id'] !== $id
                || (int)($run['summary']['store_id'] ?? 0) !== (int)$profile['definition']['store_id']
                || ($run['summary']['channel'] ?? '') !== $profile['definition']['channel']
                || !$this->files->intact($run)) {
                throw new LocalizedException(__('The current publication could not be verified.'));
            }
            return [$profile, $run, $this->offers((int)$run['id'], $sku, $limit)];
        });

        $channel = $profile['definition']['channel'];
        $store = (int)$profile['definition']['store_id'];
        $changes = $facts = [];
        foreach ($offers as $offer) {
            $key = $offer['id'];
            $values = $this->suggestions->variants($offer, $this->variantAttributes($store, $offer), $channel);
            $changes[$key] = ['sku' => $key] + $values;
            $title = $this->suggestions->titleFacts(array_replace($offer, $values), $channel);
            if (count($title) > 1) {
                $facts[$key] = $title;
            }
        }
        $orders = $remote ? $this->ai->order(array_values($facts)) : array_map('array_keys', array_values($facts));
        foreach (array_keys($facts) as $index => $key) {
            $title = $this->suggestions->title($facts[$key], $orders[$index], $channel);
            if ($title !== '') {
                $changes[$key]['title'] = $title;
            }
        }
        $changes = array_values(array_filter($changes, static fn(array $row): bool => count($row) > 1));
        $this->write($path, $this->suggestions->csv($changes, $channel));
        return [
            'profile_id' => $id,
            'revision' => (int)$profile['revision'],
            'published_run_id' => (int)$run['id'],
            'published_revision' => (int)$run['revision'],
            'offers_reviewed' => count($offers),
            'suggestions' => count($changes),
            'mode' => $remote ? AiTitles::provider() : 'local',
            'file' => $path,
        ];
    }

    private function offers(int $run, string $sku, int $limit): array
    {
        $stream = @fopen($this->files->path($run, 'offers.jsonl'), 'rb');
        if (!$stream) {
            throw new LocalizedException(__('Open the verified publication snapshot before drafting suggestions.'));
        }
        $rows = [];
        try {
            while (count($rows) < $limit && ($line = fgets($stream)) !== false) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                $key = $row['id'] ?? '';
                if (!is_string($key) || !Supplement::validSku($key)) {
                    continue;
                }
                if ($sku === '' || $sku === $key) {
                    $rows[] = $row;
                }
            }
            if (count($rows) < $limit && !feof($stream)) {
                throw new LocalizedException(__('The publication snapshot could not be read completely.'));
            }
        } finally {
            fclose($stream);
        }
        if (!$rows) {
            throw new LocalizedException(__('No eligible published SKU matches the suggestion request.'));
        }
        return $rows;
    }

    private function variantAttributes(int $store, array $offer): array
    {
        if (empty($offer['item_group_id'])) {
            return [];
        }
        foreach ($this->reader->rows($store, array_slice(Suggestions::COLUMNS, 2), 1, $offer['id']) as $product) {
            if ($product['sku'] === $offer['id'] && $product['parent_sku'] === $offer['item_group_id']) {
                return $product['variant_options'] + $product['attributes'];
            }
        }
        return [];
    }

    private function write(string $path, string $csv): void
    {
        $previous = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($previous);
        }
        if (!$file) {
            throw new LocalizedException(__('Choose a new, writable local path for the suggestion CSV.'));
        }
        $complete = false;
        try {
            $complete = fwrite($file, $csv) === strlen($csv) && fflush($file);
        } finally {
            $closed = fclose($file);
            if (!$complete || !$closed) {
                unlink($path);
            }
        }
        if (!$complete || !$closed) {
            throw new LocalizedException(__('The complete suggestion CSV could not be written.'));
        }
    }
}
