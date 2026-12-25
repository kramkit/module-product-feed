<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\GoogleInventory\Inventory as Service;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Inventory extends Command
{
    public function __construct(private readonly State $state, private readonly Service $inventory)
    {
        parent::__construct('kramkit:feed:inventory');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Plan or verify one Google inventory record, with an explicitly confirmed insert.'))
            ->addArgument('profile', InputArgument::REQUIRED, (string)__('Inventory feed profile ID'))
            ->addArgument('connection', InputArgument::REQUIRED, (string)__('Configured Google connection name'))
            ->addArgument('sku', InputArgument::REQUIRED, (string)__('Exact SKU from the published inventory snapshot'))
            ->addArgument('location', InputArgument::REQUIRED, (string)__('Exact Google store code or region ID'))
            ->addOption('apply', null, InputOption::VALUE_NONE, (string)__('Send the confirmed inventory insert and verify it'))
            ->addOption('verify', null, InputOption::VALUE_NONE, (string)__('Read back current inventory without writing'))
            ->addOption('confirm-run', null, InputOption::VALUE_REQUIRED, (string)__('Repeat the published run ID to apply or verify'))
            ->addOption('confirm-sku', null, InputOption::VALUE_REQUIRED, (string)__('Repeat the exact SKU to apply'))
            ->addOption('confirm-plan', null, InputOption::VALUE_REQUIRED, (string)__('Approval SHA-256 from the dry plan'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $profile = $this->id($input->getArgument('profile'));
        $run = $this->id($input->getOption('confirm-run'));
        $sku = $input->getOption('confirm-sku');
        $digest = $input->getOption('confirm-plan');
        $apply = $input->getOption('apply');
        $verify = $input->getOption('verify');
        if ($profile === false || $apply && $verify || ($apply || $verify) && $run === false
            || !$apply && ($sku !== null || $digest !== null)
            || !$apply && !$verify && $input->getOption('confirm-run') !== null
            || $apply && ($sku === null || $digest === null)
        ) {
            $this->write($output, ['status' => 'blocked', 'code' => 'invalid_inventory_command']);
            return self::INVALID;
        }

        try {
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => $this->inventory->run(
                $profile,
                $input->getArgument('connection'),
                $input->getArgument('sku'),
                $input->getArgument('location'),
                $apply ? 'apply' : ($verify ? 'verify' : 'plan'),
                $run === false ? null : $run,
                $sku,
                $digest
            ));
        } catch (Failure $error) {
            $result = ['status' => 'blocked', 'code' => $error->reason];
        } catch (\Throwable) {
            $result = ['status' => 'blocked', 'code' => 'inventory_operation_unavailable'];
        }

        $this->write($output, $result);
        return in_array($result['status'], ['planned', 'verified'], true) ? self::SUCCESS : self::FAILURE;
    }

    private function id(mixed $value): int|false
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
    }

    private function write(OutputInterface $output, array $result): void
    {
        $output->writeln(
            json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW
        );
    }
}
