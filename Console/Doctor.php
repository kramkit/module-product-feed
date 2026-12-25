<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Diagnostics\Doctor as Diagnostics;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Doctor extends Command
{
    public function __construct(private readonly Diagnostics $doctor)
    {
        parent::__construct('kramkit:feed:doctor');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Check product feed integration readiness without contacting providers by default.'))
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, (string)__('Select one enabled deployment connection by name.'))
            ->addOption('check-remote', null, InputOption::VALUE_NONE, (string)__('Check read access to the selected Google data source or Meta catalog.'))
            ->addOption('probe-openai', null, InputOption::VALUE_NONE, (string)__('Send one synthetic title ranking request to OpenAI. Charges may apply.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->doctor->run(
                $input->getOption('connection'),
                $input->getOption('check-remote'),
                $input->getOption('probe-openai')
            );
            $message = json_encode($result, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $result = ['status' => 'error', 'next_step' => (string)__('The integration checks could not run. Check the Magento installation and deployment configuration.')];
            $message = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $output->writeln($message, OutputInterface::OUTPUT_RAW);
        return $result['status'] === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
