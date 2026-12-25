<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use JsonException;
use KramKit\ProductFeed\Model\Storefront\Inspection;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Inspect extends Command
{
    public function __construct(private readonly State $state, private readonly Inspection $inspection)
    {
        parent::__construct('kramkit:feed:inspect');
    }

    protected function configure(): void
    {
        $this->setDescription('Compare a verified published feed with public guest storefront evidence.')
            ->addArgument('id', InputArgument::REQUIRED, 'Saved profile ID')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Exact published offer ID, normally the product SKU')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum offers to inspect, from 1 to 10', '1')
            ->addOption('fetch', null, InputOption::VALUE_NONE, 'Opt in to credential-free public HTTPS requests')
            ->addOption('html', null, InputOption::VALUE_REQUIRED, 'Local guest HTML evidence for one published offer')
            ->addOption('image', null, InputOption::VALUE_REQUIRED, 'Local feed image evidence for one published offer')
            ->addOption('tracking-id', null, InputOption::VALUE_REQUIRED, 'Observed analytics item ID for one published offer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);
            $sku = (string)$input->getOption('sku');
            $fetch = $input->getOption('fetch');
            $html = $input->getOption('html');
            $image = $input->getOption('image');
            $tracking = $input->getOption('tracking-id');
            if ($id === false || $limit === false || strlen($sku) > 512 || ($tracking !== null && !preg_match('/\A[^\p{C}]{1,512}\z/u', $tracking))) {
                throw new RuntimeException('Provide a positive profile ID, a limit from 1 to 10 and valid offer and tracking IDs.');
            }
            if (($html !== null || $image !== null || $tracking !== null) && $sku === '') {
                throw new RuntimeException('Supply --sku when using local evidence or an observed tracking ID.');
            }
            if ($fetch && ($html !== null || $image !== null)) {
                throw new RuntimeException('Choose either --fetch or the local evidence file options.');
            }
            $result = $this->state->emulateAreaCode(
                Area::AREA_CRONTAB,
                fn(): array => $this->inspection->run($id, $sku, $limit, $fetch, $html, $image, $tracking)
            );
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return match ($result['status']) {
                'pass' => 0,
                'mismatch' => 2,
                default => 3,
            };
        } catch (LocalizedException | RuntimeException | JsonException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }
}
