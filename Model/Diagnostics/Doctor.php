<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Diagnostics;

use KramKit\ProductFeed\Model\Enrichment\AiTitles;
use KramKit\ProductFeed\Model\Remote\Connection;
use Magento\Framework\Exception\LocalizedException;

class Doctor
{
    public function __construct(
        private readonly Connection $connections,
        private readonly Readiness $readiness,
        private readonly CatalogProbe $catalog,
        private readonly AiTitles $titles
    ) {
    }

    public function run(?string $name, bool $checkRemote, bool $probeOpenAi): array
    {
        $remote = $this->remote($name, $checkRemote);
        $ranking = $this->readiness->ranking();
        $ranking['live'] = $probeOpenAi ? $this->probeOpenAi($ranking) : ['status' => 'not_requested'];
        $attention = $remote['status'] === 'needs_attention' || $ranking['status'] === 'needs_attention'
            || ($probeOpenAi && $ranking['live']['status'] !== 'verified');
        return [
            'status' => $attention ? 'needs_attention' : 'ok',
            'remote' => $remote,
            'title_ranking' => $ranking,
        ];
    }

    private function remote(?string $name, bool $checkRemote): array
    {
        try {
            $settings = $this->connections->all();
        } catch (LocalizedException) {
            return [
                'status' => 'needs_attention',
                'next_step' => (string)__('Review the enabled deployment connection settings for invalid fields or duplicate destinations.'),
                'connections' => [],
            ];
        }

        if (($checkRemote && $name === null) || ($name !== null && !isset($settings[$name]))) {
            return [
                'status' => 'needs_attention',
                'next_step' => (string)__('Use --connection with the name of one enabled deployment connection.'),
                'connections' => [],
            ];
        }
        if ($name !== null) {
            $settings = [$settings[$name]];
        }
        if (!$settings) {
            return [
                'status' => 'not_configured',
                'next_step' => (string)__('Add and enable a deployment connection to use remote feed delivery.'),
                'connections' => [],
            ];
        }

        $attention = false;
        $report = [];
        foreach ($settings as $connection) {
            $entry = $this->readiness->connection($connection);
            $entry['live'] = match (true) {
                !$checkRemote => ['status' => 'not_requested'],
                $entry['status'] === 'needs_attention' => ['status' => 'blocked'],
                default => $this->catalog->check($connection),
            };
            $attention = $attention || $entry['status'] === 'needs_attention'
                || ($checkRemote && $entry['live']['status'] !== 'verified');
            $report[] = $entry;
        }
        return ['status' => $attention ? 'needs_attention' : 'configured', 'connections' => $report];
    }

    private function probeOpenAi(array $ranking): array
    {
        if ($ranking['provider'] !== 'openai' || $ranking['status'] !== 'configured') {
            return [
                'status' => 'blocked',
                'next_step' => (string)__('Configure OpenAI as the active title ranking provider before probing it.'),
            ];
        }
        try {
            $orders = $this->titles->order([['title' => 'Sample cotton T-shirt', 'color' => 'Blue']]);
            if (!empty($orders[0])) {
                return ['status' => 'verified'];
            }
        } catch (LocalizedException) {
            return [
                'status' => 'failed',
                'next_step' => (string)__('Check OpenAI key access, billing, model support and outbound connectivity.'),
            ];
        }
        return [
            'status' => 'failed',
            'next_step' => (string)__('The probe received no ranked title. Check the configured model and retry.'),
        ];
    }
}
