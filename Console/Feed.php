<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Monitor;
use KramKit\ProductFeed\Model\Priorities;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Feed extends Command
{
    private const MAX_DEFINITION_BYTES = 4_194_304;

    public function __construct(
        private readonly State $state,
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly Priorities $priorities,
        private readonly Monitor $monitor,
        private readonly Artifacts $files,
        private readonly \KramKit\ProductFeed\Model\Publication\Control $control
    ) {
        parent::__construct('kramkit:feed');
    }

    protected function configure(): void
    {
        $this->setDescription('Manage product feeds and run store-view catalog audits.')
            ->addArgument(
                'operation',
                InputArgument::REQUIRED,
                'destinations, templates, compare, list, create, show, export, preview, audit, generate, progress, stop, approve, decline, history, priorities, versions, restore, rollback, health, rotate, revoke'
            )
            ->addArgument('id', InputArgument::OPTIONAL, 'Saved profile ID or direct destination code for destinations')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Preview a specific enabled product')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Local JSON definition for create, compare or preview')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Include Google account clicks in priorities')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Profile revision to restore or run ID to stop, review or restore')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Block publication on audit errors and exit 2 on strict audit failures');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->state->emulateAreaCode(Area::AREA_CRONTAB, function () use ($input, $output) {
            try {
                $operation = $input->getArgument('operation');
                $id = (string)$input->getArgument('id');
                $path = $input->getOption('file');
                $sku = (string)$input->getOption('sku');
                if ($sku !== '' && !in_array($operation, ['preview', 'compare'], true)) {
                    throw new LocalizedException(__('Use --sku with preview or compare.'));
                }
                if ($path !== null && !in_array($operation, ['create', 'preview', 'compare'], true)) {
                    throw new LocalizedException(__('Use --file with create, preview or compare.'));
                }
                $target = $input->getOption('target');
                if (in_array($operation, ['restore', 'rollback', 'approve', 'decline', 'stop'], true) && !preg_match('/^[1-9]\d*$/D', (string)$target)) {
                    throw new LocalizedException(__('Specify the target revision or run ID with --target.'));
                }
                $result = match (true) {
                    $operation === 'destinations' => \KramKit\ProductFeed\Model\Channel\Library::destinations($id),
                    $operation === 'templates' && $id === '' => \KramKit\ProductFeed\Model\Channel\Library::catalog(),
                    $operation === 'compare' && $id === '' && $path !== null =>
                        $this->runner->compareTemplates($this->inputFile($path), $sku),
                    $operation === 'priorities' && preg_match('/^[1-9]\d*$/D', $id) =>
                        $this->priorities->report((int)$id, (string)$input->getOption('connection')),
                    $operation === 'health' && $id === '' => $this->monitor->health(),
                    $operation === 'list' => $this->profiles->all(),
                    $operation === 'create' && $id === '' => ['id' => $this->profiles->save($this->inputFile($path))],
                    $operation === 'preview' && $path !== null && $id === '' =>
                        $this->runner->preview($this->inputFile($path), $sku),
                    preg_match('/^[1-9]\d*$/D', $id) && $path === null => $this->operation($operation, (int)$id, $sku, (bool)$input->getOption('strict'), (int)$target),
                    default => throw new LocalizedException(__('Supply a profile ID or JSON file.')),
                };
                $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
                if (isset($result['healthy']) && !$result['healthy']) {
                    return 1;
                }
                if (in_array($result['status'] ?? '', ['failed', 'blocked', 'stopped'], true)) {
                    return 1;
                }
                $summary = $result['summary'] ?? $result;
                $failed = !empty($summary['counts']['errors']) || !empty($summary['reason']);
                return $input->getOption('strict') && $failed ? 2 : 0;
            } catch (LocalizedException | \JsonException $error) {
                $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
                return 1;
            }
        });
    }

    private function inputFile(?string $path): array
    {
        if (!$path || !stream_is_local($path) || !is_file($path) || !is_readable($path)
            || filesize($path) > self::MAX_DEFINITION_BYTES) {
            throw new LocalizedException(__('Provide a readable local JSON file of at most 4 MiB.'));
        }
        $json = @file_get_contents($path, false, null, 0, self::MAX_DEFINITION_BYTES + 1);
        if ($json === false || strlen($json) > self::MAX_DEFINITION_BYTES) {
            throw new LocalizedException(__('Provide a readable local JSON file of at most 4 MiB.'));
        }
        $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new LocalizedException(__('The profile definition must be a JSON object.'));
        }
        return $value;
    }

    private function operation(string $action, int $id, string $sku, bool $strict, int $target): array
    {
        $profile = $this->profiles->get($id);
        if ($action === 'progress') {
            return $this->control->progress($id) ?? ['status' => 'idle'];
        }
        if ($action === 'stop') {
            if (!$this->control->stop($id, $target)) {
                throw new LocalizedException(__('The selected run is no longer active.'));
            }
            return ['status' => 'stop_requested', 'run_id' => $target];
        }
        if ($action === 'health') {
            return $this->monitor->health($id);
        }
        if ($action === 'export') {
            return $profile['definition'];
        }
        if ($action === 'versions') {
            return $this->profiles->versions($id);
        }
        if ($action === 'approve' || $action === 'decline') {
            return $this->runner->decide($id, (int)$profile['revision'], $target, $action === 'approve');
        }
        if ($action === 'restore' || $action === 'rollback') {
            if ($action === 'restore') {
                $this->profiles->restore($id, (int)$profile['revision'], $target);
            } else {
                $this->profiles->rollback($id, (int)$profile['revision'], $target, (int)$profile['published_id']);
            }
            return $this->profiles->get($id);
        }
        if ($action === 'show') {
            return $profile;
        }
        if ($action === 'history') {
            return $this->profiles->history($id);
        }
        if ($action === 'compare') {
            return $this->runner->compareTemplates($profile['definition'], $sku);
        }
        if ($action === 'preview') {
            return $this->runner->preview($profile['definition'], $sku);
        }
        if (in_array($action, ['rotate', 'revoke'], true)) {
            return ['url' => $this->profiles->task($id, (int)$profile['revision'], $action)];
        }
        if (!in_array($action, ['generate', 'audit'], true)) {
            throw new LocalizedException(__('Unknown operation. See kramkit:feed --help.'));
        }
        $run = $this->runner->execute($id, $action, $strict);
        if ($run['status'] !== 'failed') {
            $run['changes'] = $this->files->download($run, 'changes');
            $run['report'] = $this->files->download($run, 'report');
            if (in_array($run['status'], ['published', 'review'], true)) {
                $run['feed'] = $this->files->download($run, 'feed');
            }
        }
        return $run;
    }
}
