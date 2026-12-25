<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Classification\Reranker;
use KramKit\ProductFeed\Model\Classification\Workflow;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Classify extends Command
{
    public function __construct(private readonly State $state, private readonly Workflow $workflow)
    {
        parent::__construct('kramkit:feed:classify');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Draft Google product category suggestions for review.'))
            ->addArgument('profile_id', InputArgument::REQUIRED, (string)__('Saved profile ID'))
            ->addOption('taxonomy', null, InputOption::VALUE_REQUIRED, (string)__('Local UTF-8 Google taxonomy text file with numeric IDs'))
            ->addOption('file', null, InputOption::VALUE_REQUIRED, (string)__('New local path for the review CSV'))
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, (string)__('Maximum number of published offers to inspect'))
            ->addOption('cursor', null, InputOption::VALUE_REQUIRED, (string)__('Continue with the next_cursor from the preceding review'))
            ->addOption('ai', null, InputOption::VALUE_NONE, (string)__('Use OpenAI to choose among ambiguous categories. Charges may apply.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = filter_var($input->getArgument('profile_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $taxonomy = (string)$input->getOption('taxonomy');
            $file = (string)$input->getOption('file');
            $cursor = (string)$input->getOption('cursor');
            $ai = (bool)$input->getOption('ai');
            $limit = filter_var(
                $input->getOption('limit') ?? ($ai ? Reranker::MAX_ITEMS : Workflow::DEFAULT_LOCAL),
                FILTER_VALIDATE_INT
            );
            if ($id === false || $limit === false || $taxonomy === '' || $file === '') {
                throw new LocalizedException(__('Supply a profile ID, --taxonomy, --file and an integer for any --limit.'));
            }
            $result = $this->state->emulateAreaCode(
                Area::AREA_CRONTAB,
                fn(): array => $this->workflow->run($id, $taxonomy, $file, $limit, $ai, $cursor)
            );
            $output->writeln(
                json_encode($result, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );
            return self::SUCCESS;
        } catch (LocalizedException | \JsonException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
