<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Export\Parquet as Export;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Parquet extends Command
{
    public function __construct(private readonly State $state, private readonly Export $export)
    {
        parent::__construct('kramkit:feed:parquet');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Export the current approved feed offer snapshot as Apache Parquet.'))
            ->addArgument('id', InputArgument::REQUIRED, (string)__('Saved feed profile ID'))
            ->addOption('name', null, InputOption::VALUE_REQUIRED, (string)__('File name within the private local export directory'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $result = ['status' => 'blocked', 'code' => 'invalid_profile_id'];
        } else {
            try {
                $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB,
                    fn(): array => $this->export->export($id, $input->getOption('name')));
            } catch (Failure $failure) {
                $result = ['status' => 'blocked', 'code' => $failure->reason];
            } catch (\Throwable) {
                $result = ['status' => 'blocked', 'code' => 'parquet_export_unavailable'];
            }
        }
        $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return match (true) {
            $id === false || ($result['code'] ?? null) === 'invalid_parquet_name' => self::INVALID,
            $result['status'] === 'exported' => self::SUCCESS,
            default => self::FAILURE,
        };
    }
}
