<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Diagnostics\Pilot as Diagnostics;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Pilot extends Command
{
    public function __construct(private readonly State $state, private readonly Diagnostics $pilot)
    {
        parent::__construct('kramkit:feed:pilot');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Verify the current published feed and offer snapshot for a store-view pilot.'))
            ->addArgument('id', InputArgument::REQUIRED, (string)__('Saved feed profile ID'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $result = $this->error('invalid_profile_id', (string)__('Supply a positive saved feed profile ID.'));
        } else {
            try {
                $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => $this->pilot->run($id));
            } catch (\Throwable) {
                $result = $this->error('pilot_check_unavailable', (string)__('Check Magento access and the local feed storage, then run the pilot again.'));
            }
        }
        $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return match (true) {
            $id === false => self::INVALID,
            $result['status'] === 'ready' => self::SUCCESS,
            default => self::FAILURE,
        };
    }

    private function error(string $code, string $nextStep): array
    {
        return ['status' => 'blocked', 'scope' => [], 'checks' => [], 'blockers' => [['code' => $code, 'next_step' => $nextStep]]];
    }
}
