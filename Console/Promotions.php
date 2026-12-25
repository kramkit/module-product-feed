<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Promotions\Workflow;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Promotions extends Command
{
    public function __construct(private readonly State $state, private readonly Workflow $workflow)
    {
        parent::__construct('kramkit:feed:promotions');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Review cart price rules and export selected Google Merchant Center promotions to a local file.'))
            ->addArgument('action', InputArgument::REQUIRED, (string)__('preview or export'))
            ->addOption('store', null, InputOption::VALUE_REQUIRED, (string)__('Active storefront store view code'))
            ->addOption('destination', null, InputOption::VALUE_REQUIRED, (string)__('shopping_ads or free_listings'), 'shopping_ads')
            ->addOption('rule', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, (string)__('Cart rule ID to preview. Repeat to select more.'))
            ->addOption('after', null, InputOption::VALUE_REQUIRED, (string)__('Preview cursor returned by the previous page'), '0')
            ->addOption('review', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, (string)__('Review value for a selected rule. Repeat to select more.'))
            ->addOption('confirm-public', null, InputOption::VALUE_NONE, (string)__('Confirm the selected offers and coupon codes are intended for public use.'))
            ->addOption('file', null, InputOption::VALUE_REQUIRED, (string)__('New private .tsv or .txt output path'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $after = filter_var($input->getOption('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($after === false) {
                throw new LocalizedException(__('Supply a nonnegative integer preview cursor.'));
            }
            $action = $input->getArgument('action');
            if (($action === 'preview' && ($input->getOption('review') || $input->getOption('confirm-public') || $input->getOption('file') !== null))
                || ($action === 'export' && ($after > 0 || $input->getOption('rule')))) {
                throw new LocalizedException(__('Use --rule and --after for preview, and --review, --confirm-public and --file for export.'));
            }
            $store = (string)$input->getOption('store');
            $destination = (string)$input->getOption('destination');
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => match ($action) {
                'preview' => $this->workflow->preview($store, $destination, $input->getOption('rule'), $after),
                'export' => $this->workflow->export(
                    $store, $destination, $input->getOption('review'), $input->getOption('confirm-public'), (string)$input->getOption('file')
                ),
                default => throw new LocalizedException(__('Choose preview or export.')),
            });
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (\Throwable) {
            $output->writeln((string)__('The promotions action could not be completed.'), OutputInterface::OUTPUT_RAW);
        }
        return self::FAILURE;
    }
}
