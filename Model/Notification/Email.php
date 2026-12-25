<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Notification;

use Magento\Framework\App\Area;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Psr\Log\LoggerInterface;

class Email
{
    private const ROOT = 'kramkit_feed_notifications';
    private const TEMPLATE = 'kramkit_product_feed_outcome';
    private const RUN_EVENTS = ['published', 'blocked', 'failed', 'review'];
    private const DELIVERY_EVENTS = ['remote_success', 'remote_failure'];
    private const SENDERS = ['general', 'sales', 'support', 'custom1', 'custom2'];

    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly FlagManager $flags,
        private readonly LockManagerInterface $locks,
        private readonly TransportBuilderFactory $transports,
        private readonly LoggerInterface $logger
    ) {
    }

    public function completed(array $profile, array $run): void
    {
        $event = $run['status'] ?? null;
        if (in_array($event, self::RUN_EVENTS, true)
            && $this->positiveId($run['profile_id'] ?? null) === $this->positiveId($profile['id'] ?? null)) {
            $this->send($profile, $this->positiveId($run['id'] ?? null), 0, $event);
        }
    }

    /** Call only for a successful upload or after recording a terminal connection failure. */
    public function delivery(array $profile, int $runId, int $remoteId, bool $successful): void
    {
        if ($remoteId > 0) {
            $this->send($profile, $runId, $remoteId, $successful ? 'remote_success' : 'remote_failure');
        }
    }

    private function send(array $profile, int $runId, int $remoteId, string $event): void
    {
        $profileId = $this->positiveId($profile['id'] ?? null);
        $storeId = $this->positiveId($profile['definition']['store_id'] ?? null);
        if ($profileId < 1 || $storeId < 1 || $runId < 1) {
            return;
        }

        $context = ['profile_id' => $profileId, 'store_id' => $storeId, 'run_id' => $runId, 'event' => $event];
        try {
            $settings = $this->settings($profileId, $storeId, $event);
            if ($settings === null || !$this->reserve($profileId, $storeId, $remoteId, $event, $runId)) {
                return;
            }
            $vars = [
                'profile_id' => $profileId, 'store_id' => $storeId, 'run_id' => $runId, 'remote_id' => $remoteId,
                $event => true,
            ];
            foreach ($settings['recipients'] as $recipient) {
                try {
                    $this->transports->create()
                        ->setTemplateIdentifier(self::TEMPLATE)
                        ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                        ->setTemplateVars($vars)
                        ->setFromByScope($settings['sender'], $storeId)
                        ->addTo($recipient)
                        ->getTransport()
                        ->sendMessage();
                } catch (\Throwable) {
                    $this->logger->warning('Product feed email delivery failed.', $context);
                }
            }
        } catch (\Throwable) {
            $this->logger->warning('Product feed email preparation failed.', $context);
        }
    }

    private function settings(int $profileId, int $storeId, string $event): ?array
    {
        $config = $this->deployment->get(self::ROOT);
        if (!is_array($config) || ($config['enabled'] ?? false) !== true || !is_array($config['profiles'] ?? null)) {
            return null;
        }
        $settings = $config['profiles'][$profileId] ?? null;
        if (!is_array($settings) || ($settings['store_id'] ?? null) !== $storeId
            || !is_array($settings['events'] ?? null) || !array_is_list($settings['events'])
            || !in_array($event, $settings['events'], true)) {
            return null;
        }
        foreach ($settings['events'] as $allowedEvent) {
            if (!in_array($allowedEvent, [...self::RUN_EVENTS, ...self::DELIVERY_EVENTS], true)) {
                return null;
            }
        }

        $sender = $settings['sender'] ?? 'general';
        $recipients = $settings['recipients'] ?? null;
        if (!in_array($sender, self::SENDERS, true) || !is_array($recipients) || !array_is_list($recipients)
            || !$recipients || count($recipients) > 10) {
            return null;
        }
        $allowlist = [];
        foreach ($recipients as $address) {
            if (!is_string($address) || strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)
                || preg_match('/[\x00-\x20\x7f]/', $address)) {
                return null;
            }
            $allowlist[strtolower($address)] ??= $address;
        }
        return ['sender' => $sender, 'recipients' => array_values($allowlist)];
    }

    private function reserve(int $profileId, int $storeId, int $remoteId, string $event, int $runId): bool
    {
        $key = "kramkit_feed_mail_{$profileId}_{$storeId}_{$remoteId}_{$event}";
        if (!$this->locks->lock($key, 0)) {
            return false;
        }
        try {
            // Reserve before SMTP. A timeout after acceptance cannot trigger a duplicate on the next feed retry.
            return $runId > (int)$this->flags->getFlagData($key) && $this->flags->saveFlag($key, $runId);
        } finally {
            $this->locks->unlock($key);
        }
    }

    private function positiveId(mixed $value): int
    {
        return is_int($value) || is_string($value)
            ? (int)filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : 0;
    }
}
