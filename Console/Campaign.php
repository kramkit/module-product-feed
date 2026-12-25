<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Campaign\Report;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Campaign extends Command
{
    public function __construct(private readonly State $app, private readonly Report $report)
    {
        parent::__construct('kramkit:feed:campaign');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Compare campaign cohorts from a verified feed publication.'))
            ->addArgument('profile', InputArgument::REQUIRED, (string)__('Feed profile ID'))
            ->addOption('metrics', null, InputOption::VALUE_REQUIRED, (string)__('Local aggregate metrics CSV'))
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, (string)__('Google Merchant connection name'))
            ->addOption('from', null, InputOption::VALUE_REQUIRED, (string)__('First Google report date (YYYY-MM-DD)'))
            ->addOption('to', null, InputOption::VALUE_REQUIRED, (string)__('Last Google report date (YYYY-MM-DD)'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->app->emulateAreaCode(Area::AREA_CRONTAB, function () use ($input, $output): int {
            try {
                $id = filter_var(
                    $input->getArgument('profile'),
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($id === false) {
                    throw new LocalizedException(__('Supply a valid feed profile ID.'));
                }
                $metrics = $input->getOption('metrics');
                $connection = $input->getOption('connection');
                $from = $input->getOption('from');
                $to = $input->getOption('to');
                $incompleteGoogleSource = $connection === '' || $metrics !== null || $from === null || $to === null;
                if (
                    ($connection !== null && $incompleteGoogleSource)
                    || ($connection === null && ($from !== null || $to !== null))
                ) {
                    throw new LocalizedException(__('Use a metrics CSV or a Merchant connection with both dates.'));
                }

                $output->writeln(json_encode(
                    $this->report->run($id, $metrics, $connection, $from, $to),
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                ), OutputInterface::OUTPUT_RAW);
                return self::SUCCESS;
            } catch (Failure $failure) {
                $output->writeln(
                    (string)__('Google Merchant report failed (%1).', $failure->reason),
                    OutputInterface::OUTPUT_RAW
                );
            } catch (LocalizedException $exception) {
                $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            } catch (\Throwable) {
                $output->writeln((string)__('The campaign report is unavailable.'), OutputInterface::OUTPUT_RAW);
            }
            return self::FAILURE;
        });
    }
}
