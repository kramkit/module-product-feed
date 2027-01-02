<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Listing\Workflow;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Listing extends Command
{
    private const MAX_BATCH_BYTES = 65_536;

    public function __construct(private readonly State $app, private readonly Workflow $workflow)
    {
        parent::__construct('kramkit:feed:listing');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Prepare, submit and verify new seller listings from an approved publication.'))
            ->addArgument('operation', InputArgument::REQUIRED, 'plan, check, advance, observe or status')
            ->addArgument('profile', InputArgument::REQUIRED, (string)__('Approved listing profile ID'))
            ->addArgument('connection', InputArgument::REQUIRED, (string)__('Deployment connection name'))
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, (string)__('Exact seller SKU'))
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, (string)__('Current plan digest for one write step'))
            ->addOption('file', null, InputOption::VALUE_REQUIRED, (string)__('Local JSON list of up to 20 SKU selections'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->app->emulateAreaCode(Area::AREA_CRONTAB, function () use ($input, $output): int {
            try {
                $id = filter_var($input->getArgument('profile'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $action = (string)$input->getArgument('operation');
                $sku = $input->getOption('sku');
                $confirm = $input->getOption('confirm');
                $file = $input->getOption('file');
                if (!$id || ($file === null) === ($sku === null) || $file !== null && $confirm !== null) {
                    throw new Failure('invalid_listing_arguments');
                }
                $requests = [['sku' => $sku, 'confirm' => $confirm]];
                if ($file !== null) {
                    if (!is_string($file) || str_contains($file, '://') || !is_file($file) || !is_readable($file)
                        || filesize($file) > self::MAX_BATCH_BYTES) {
                        throw new Failure('invalid_listing_file');
                    }
                    $json = @file_get_contents($file, false, null, 0, self::MAX_BATCH_BYTES + 1);
                    if ($json === false || strlen($json) > self::MAX_BATCH_BYTES) {
                        throw new Failure('invalid_listing_file');
                    }
                    $requests = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
                    if (!is_array($requests)) {
                        throw new Failure('invalid_listing_file');
                    }
                }
                $results = $this->workflow->batch($action, $id, (string)$input->getArgument('connection'), $requests);
                $this->write($output, $file === null ? $results[0] : $results);
                $states = array_column($results, 'state');
                if (array_intersect($states, ['not_started', 'conflict', 'rejected', 'unconfirmed', 'skipped', 'blocked'])) {
                    return self::FAILURE;
                }
                if ($action === 'plan' || $action === 'check') {
                    return array_diff($states, ['ready', 'planned']) ? self::FAILURE : self::SUCCESS;
                }
                return array_diff($states, ['active']) ? 2 : self::SUCCESS;
            } catch (Failure $failure) {
                $this->write($output, ['state' => 'blocked', 'code' => $failure->reason]);
            } catch (LocalizedException $error) {
                $this->write($output, ['state' => 'blocked', 'message' => $error->getMessage()]);
            } catch (\Throwable) {
                $this->write($output, ['state' => 'blocked', 'code' => 'listing_operation_unavailable']);
            }
            return self::FAILURE;
        });
    }

    private function write(OutputInterface $output, array $result): void
    {
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
    }
}
