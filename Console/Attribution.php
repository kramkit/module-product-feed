<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Attribution\Report;
use KramKit\ProductFeed\Model\Attribution\Spend;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Attribution extends Command
{
    public function __construct(private readonly Report $report, private readonly Spend $spend)
    {
        parent::__construct('kramkit:feed:attribution');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Report product feed clicks and attributed merchandise sales.'))
            ->addArgument('profile', InputArgument::REQUIRED, (string)__('Feed profile ID'))
            ->addOption('from', null, InputOption::VALUE_REQUIRED, (string)__('First click date in UTC (YYYY-MM-DD)'))
            ->addOption('to', null, InputOption::VALUE_REQUIRED, (string)__('Last click date in UTC (YYYY-MM-DD)'))
            ->addOption('store', null, InputOption::VALUE_REQUIRED, (string)__('Store view ID for a historical report'))
            ->addOption('spend', null, InputOption::VALUE_REQUIRED, (string)__('Measured spend for the same scope and dates'))
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, (string)__('Three-letter spend currency'))
            ->addOption('spend-source', null, InputOption::VALUE_REQUIRED, (string)__('Configured Meta Ads campaign spend source'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $profile = $this->positiveId($input->getArgument('profile'));
            $store = $input->getOption('store');
            $storeId = $store === null ? null : $this->positiveId($store);
            $from = (string)$input->getOption('from');
            $to = (string)$input->getOption('to');
            $amount = $input->getOption('spend');
            $currency = $input->getOption('currency');
            $source = $input->getOption('spend-source');
            if ($source !== null) {
                if ($amount !== null || $currency !== null) {
                    throw new LocalizedException(__('Choose a spend source or a manual spend amount and currency.'));
                }
                $measured = $this->spend->fetch($source, $profile, $storeId, $from, $to);
                $amount = $measured['amount'];
                $currency = $measured['currency'];
                $storeId = $measured['store_id'];
            }
            $report = $this->report->run($profile, $from, $to, $amount, $currency, $storeId);
            if ($source !== null) {
                $report['measured_spend_source'] = $source;
            }
            $output->writeln(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
            ), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (\Throwable) {
            $output->writeln((string)__('The product feed attribution report is unavailable.'), OutputInterface::OUTPUT_RAW);
        }
        return self::FAILURE;
    }

    private function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new LocalizedException(__('Enter a positive feed profile or store view ID.'));
        }
        return $id;
    }
}
