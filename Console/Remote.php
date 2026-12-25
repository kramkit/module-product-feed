<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Console;

use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Service;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Remote extends Command
{
    public function __construct(private readonly State $app, private readonly Service $service)
    {
        parent::__construct('kramkit:feed:remote');
    }

    protected function configure(): void
    {
        $this->setDescription((string)__('Deliver published feeds and monitor remote catalog status.'))
            ->addArgument('operation', InputArgument::REQUIRED, (string)__('status, plan, verify, sync, baseline, retry, reconcile, delete or insights'))
            ->addArgument('profile', InputArgument::REQUIRED, (string)__('Feed profile ID'))
            ->addArgument('connection', InputArgument::REQUIRED, (string)__('Remote connection name'))
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, (string)__('Exact product SKU'))
            ->addOption('confirm-sku', null, InputOption::VALUE_REQUIRED, (string)__('Repeat the exact SKU to authorize deletion'))
            ->addOption('from', null, InputOption::VALUE_REQUIRED, (string)__('First report date in YYYY-MM-DD format'))
            ->addOption('to', null, InputOption::VALUE_REQUIRED, (string)__('Last report date in YYYY-MM-DD format'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->app->emulateAreaCode(Area::AREA_CRONTAB, function () use ($input, $output): int {
            try {
                $id = filter_var($input->getArgument('profile'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new LocalizedException(__('Supply a valid feed profile ID.'));
                }
                $action = (string)$input->getArgument('operation');
                $name = (string)$input->getArgument('connection');
                $sku = $input->getOption('sku');
                $confirmation = $input->getOption('confirm-sku');
                $from = $input->getOption('from');
                $to = $input->getOption('to');
                if ($sku !== null && ($sku === '' || strlen($sku) > 255
                    || !in_array($action, ['status', 'retry', 'reconcile', 'delete', 'plan', 'verify', 'sync'], true))
                    || $confirmation !== null && $action !== 'delete'
                    || ($from !== null || $to !== null) && $action !== 'insights'
                ) {
                    throw new LocalizedException(__('The supplied options are invalid for this operation.'));
                }
                $result = match ($action) {
                    'plan', 'verify' => $this->service->inspect($id, $name, (string)$sku, $action === 'verify'),
                    'status' => $this->service->status($id, $name, $sku),
                    'sync', 'baseline', 'retry' => $this->service->sync($id, $name, $action, $sku),
                    'reconcile' => $this->service->reconcile($id, $name, (string)$sku),
                    'delete' => $this->service->delete($id, $name, (string)$sku, $confirmation ?? ''),
                    'insights' => $this->service->insights($id, $name, $from ?? '', $to ?? ''),
                    default => throw new LocalizedException(__('Unknown operation. See kramkit:feed:remote --help.')),
                };
                $output->writeln(json_encode(
                    $result,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
                ), OutputInterface::OUTPUT_RAW);
                return in_array($result['state'] ?? '', ['failed', 'retry', 'invalid_feed', 'rollback_hold', 'waiting_for_feed', 'waiting_for_readback', 'different', 'review_unconfirmed'], true)
                    || in_array($result['item']['state'] ?? '', ['failed', 'unconfirmed', 'confirming', 'retry'], true)
                    || !empty($result['counts']['confirming']) || !empty($result['counts']['failed']) || !empty($result['counts']['unconfirmed'])
                    ? self::FAILURE : self::SUCCESS;
            } catch (Failure $failure) {
                $output->writeln((string)__('Remote operation failed (%1).', $failure->reason), OutputInterface::OUTPUT_RAW);
            } catch (LocalizedException $exception) {
                $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            } catch (\Throwable) {
                $output->writeln((string)__('Remote operation unavailable.'), OutputInterface::OUTPUT_RAW);
            }
            return self::FAILURE;
        });
    }
}
