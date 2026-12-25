<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Refresh extends Command
{
    public function __construct(private readonly State $state, private readonly Runner $runner)
    {
        parent::__construct('kramkit:feed:refresh');
    }

    protected function configure(): void
    {
        $this->setDescription('Refresh the guest prices and stock of already published offers.')
            ->addArgument('id', InputArgument::REQUIRED, 'Saved profile ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $output->writeln('Provide a positive profile ID.', OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
        try {
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => $this->runner->refresh($id));
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return in_array($result['status'], ['published', 'unchanged'], true) ? self::SUCCESS : self::FAILURE;
        } catch (LocalizedException | \JsonException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
