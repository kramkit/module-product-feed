<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Optimization\Recommendations;
use KramKit\ProductFeed\Model\Optimization\Workflow;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Optimize extends Command
{
    public function __construct(private readonly State $state, private readonly Workflow $workflow)
    {
        parent::__construct('kramkit:feed:optimize');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Process suggestions from verified feed copy and review them before use.'))
            ->addArgument('action', InputArgument::REQUIRED, (string)__('enqueue, work, status, export, approve, reject or retry'))
            ->addArgument('id', InputArgument::REQUIRED, (string)__('Profile ID for enqueue, job ID for other actions'))
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, (string)__('local-title, local-description or openai'), Recommendations::TITLE)
            ->addOption('max-offers', null, InputOption::VALUE_REQUIRED, (string)__('Number of snapshot offers to scan. Required for OpenAI.'))
            ->addOption('send-to-openai', null, InputOption::VALUE_NONE, (string)__('Authorize an OpenAI job or retry. API fees may apply.'))
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, (string)__('Exact SKU to approve or reject. Repeat to select more.'))
            ->addOption('file', null, InputOption::VALUE_REQUIRED, (string)__('New local path for the review CSV.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = $this->positive($input->getArgument('id'));
            $action = $input->getArgument('action');
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => match ($action) {
                'enqueue' => $this->workflow->enqueue(
                    $id,
                    $input->getOption('mode'),
                    $input->getOption('max-offers') === null ? null : $this->positive($input->getOption('max-offers')),
                    $input->getOption('send-to-openai')
                ),
                'work' => $this->workflow->work($id),
                'status' => $this->workflow->status($id),
                'export' => $this->workflow->export($id, (string)$input->getOption('file')),
                'approve', 'reject' => $this->workflow->decide($id, $input->getOption('sku'), $action === 'approve'),
                'retry' => $this->workflow->retry($id, $input->getOption('send-to-openai')),
                default => throw new LocalizedException(__('Choose a supported optimization action.')),
            });
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $action === 'work' && in_array($result['state'], ['failed', 'stale', 'processing'], true)
                ? self::FAILURE : self::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (\Throwable) {
            $output->writeln((string)__('The optimization action could not be completed.'), OutputInterface::OUTPUT_RAW);
        }
        return self::FAILURE;
    }

    private function positive(mixed $value): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false) {
            throw new LocalizedException(__('Supply a positive integer for the ID and any offer limit.'));
        }
        return $number;
    }
}
