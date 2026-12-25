<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Insights\Report;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Insights extends Command
{
    public function __construct(private readonly Report $report)
    {
        parent::__construct('kramkit:feed:insights');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Compare two completed UTC weeks of consented feed attribution.'))
            ->addArgument('profile', InputArgument::OPTIONAL, (string)__('Feed profile ID. Omit to compare all profiles.'))
            ->addOption('recent-spend', null, InputOption::VALUE_REQUIRED, (string)__('Measured spend for the recent week'))
            ->addOption('previous-spend', null, InputOption::VALUE_REQUIRED, (string)__('Measured spend for the previous week'))
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, (string)__('Shared three-letter spend currency'))
            ->addOption('spend-through', null, InputOption::VALUE_REQUIRED, (string)__('Recent spend period end in UTC (YYYY-MM-DD)'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $argument = $input->getArgument('profile');
            $profile = $argument === null ? null : filter_var(
                $argument,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($profile === false) {
                throw new LocalizedException(__('Enter a positive feed profile ID.'));
            }

            $spend = [
                'recent' => $input->getOption('recent-spend'),
                'previous' => $input->getOption('previous-spend'),
                'currency' => $input->getOption('currency'),
                'through' => $input->getOption('spend-through'),
            ];
            $hasSpend = array_filter($spend, static fn(?string $value): bool => $value !== null) !== [];
            $result = $this->report->run($profile, $hasSpend ? $spend : null);
            $this->writeJson($output, $result);
            return in_array('unavailable', array_column($result['profiles'], 'status'), true)
                ? self::FAILURE : self::SUCCESS;
        } catch (LocalizedException $error) {
            $this->writeJson($output, ['error' => $error->getMessage()]);
        } catch (\Throwable) {
            $this->writeJson($output, ['error' => (string)__('The feed insights report is unavailable.')]);
        }
        return self::FAILURE;
    }

    private function writeJson(OutputInterface $output, array $result): void
    {
        $output->writeln(json_encode(
            $result,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ), OutputInterface::OUTPUT_RAW);
    }
}
