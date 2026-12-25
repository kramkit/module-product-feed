<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Enrichment\CopyDraft as Draft;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CopyDraft extends Command
{
    public function __construct(private readonly State $state, private readonly Draft $draft)
    {
        parent::__construct('kramkit:feed:copy');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Draft product titles and descriptions from approved feed facts for review.'))
            ->addArgument('id', InputArgument::REQUIRED, (string)__('Saved feed profile ID'))
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, (string)__('Exact published SKU. Repeat for a small batch.'))
            ->addOption('file', null, InputOption::VALUE_REQUIRED, (string)__('New local draft CSV path'))
            ->addOption('send-to-openai', null, InputOption::VALUE_NONE, (string)__('Authorize sending reviewed text facts for the selected SKUs to OpenAI. API fees may apply.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $path = $input->getOption('file');
            if ($id === false || !is_string($path) || $path === '') {
                throw new LocalizedException(__('Supply a positive profile ID, an exact --sku, and a new --file path.'));
            }
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => $this->draft->run(
                $id,
                $input->getOption('sku'),
                $path,
                $input->getOption('send-to-openai')
            ));
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (LocalizedException $failure) {
            $output->writeln($failure->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (\Throwable) {
            $output->writeln((string)__('The product copy draft could not be completed.'), OutputInterface::OUTPUT_RAW);
        }
        return self::FAILURE;
    }
}
