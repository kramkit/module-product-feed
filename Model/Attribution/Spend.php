<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Spend
{
    private const META = 'https://graph.facebook.com/v27.0/';
    private const UTC_ZONES = ['UTC', 'Etc/UTC', 'GMT', 'Etc/GMT'];

    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly Config $config,
        private readonly Profiles $profiles,
        private readonly StoreManagerInterface $stores,
        private readonly Http $http
    ) {
    }

    public function fetch(string $source, int $profileId, ?int $storeId, string $from, string $to): array
    {
        $start = $this->date($from);
        $end = $this->date($to);
        if ($start > $end || $start->diff($end)->days >= 366 || $to >= gmdate('Y-m-d')) {
            throw new LocalizedException(__('Choose up to 366 completed UTC days for Meta Ads spend.'));
        }

        $profile = $this->profiles->get($profileId);
        $definition = $profile['definition'];
        $profileStore = (int)$definition['store_id'];
        $storeId ??= $profileStore;
        $settings = $this->settings($source);
        if ($settings['profile_id'] !== $profileId || $settings['store_id'] !== $storeId || $storeId !== $profileStore
            || empty($definition['attribution_enabled']) || empty($profile['published_id'])
            || $this->config->store($storeId) === null || ($definition['utm_id'] ?? null) !== $settings['campaign_id']) {
            throw new LocalizedException(__('The spend source must match the published attribution profile, store view and campaign ID.'));
        }

        $publication = $this->profiles->run((int)$profile['published_id']);
        if ((int)$publication['profile_id'] !== $profileId || (int)$publication['revision'] !== (int)$profile['revision']
            || $publication['status'] !== 'published') {
            throw new LocalizedException(__('Publish the current attribution profile revision before reading Meta Ads spend.'));
        }
        if ($from < $settings['first_day_utc']) {
            throw new LocalizedException(__('The report starts before this campaign was assigned to the feed profile.'));
        }

        $accountId = $settings['account_id'];
        $currency = $settings['currency'];
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->stores->getStore($storeId);
        if ($store->getBaseCurrencyCode() !== $currency) {
            throw new LocalizedException(__('The spend source currency must match the Magento store base currency.'));
        }
        $campaignId = $settings['campaign_id'];
        try {
            $token = Connection::secret($settings, 'token_env');
            $account = $this->http->json('GET', self::META . 'act_' . $accountId, $token, ['query' => [
                'fields' => 'account_id,currency,timezone_name,timezone_offset_hours_utc',
            ]]);
            if (($account['account_id'] ?? null) !== $accountId || ($account['currency'] ?? null) !== $currency
                || !in_array($account['timezone_name'] ?? null, self::UTC_ZONES, true)
                || !is_numeric($account['timezone_offset_hours_utc'] ?? null)
                || (float)$account['timezone_offset_hours_utc'] !== 0.0) {
                throw new LocalizedException(__('The Meta ad account identity, currency or UTC time zone did not match the spend source.'));
            }
            $insights = $this->http->json('GET', self::META . $campaignId . '/insights', $token, ['query' => [
                'fields' => 'account_id,account_currency,campaign_id,date_start,date_stop,spend',
                'level' => 'campaign',
                'time_increment' => 'all_days',
                'time_range' => json_encode(['since' => $from, 'until' => $to], JSON_THROW_ON_ERROR),
                'limit' => 2,
            ]]);
        } catch (Failure) {
            throw new LocalizedException(__('Meta Ads spend is unavailable. Check the reporting credential and campaign access.'));
        }

        $data = $insights['data'] ?? null;
        $paging = $insights['paging'] ?? [];
        $row = is_array($data) && array_is_list($data) && count($data) === 1 ? $data[0] : null;
        if (!is_array($row) || !is_array($paging) || array_key_exists('next', $paging) || array_key_exists('previous', $paging)
            || ($row['account_id'] ?? null) !== $accountId || ($row['campaign_id'] ?? null) !== $campaignId
            || ($row['account_currency'] ?? null) !== $currency || ($row['date_start'] ?? null) !== $from
            || ($row['date_stop'] ?? null) !== $to || !is_string($row['spend'] ?? null)
            || !preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?\z/', $row['spend'])) {
            throw new LocalizedException(__('Meta Ads did not return one complete spend total for the requested campaign and dates.'));
        }

        return ['amount' => $row['spend'], 'currency' => $currency, 'store_id' => $storeId];
    }

    private function settings(string $name): array
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/', $name)) {
            throw new LocalizedException(__('Enter a configured Meta Ads spend source name.'));
        }
        $sources = $this->deployment->get(Config::ROOT . '/spend_sources');
        $source = is_array($sources) ? ($sources[$name] ?? null) : null;
        if (!is_array($source) || ($source['enabled'] ?? false) !== true || ($source['type'] ?? null) !== 'meta'
            || !is_int($source['profile_id'] ?? null) || !is_int($source['store_id'] ?? null)
            || !$this->matches($source, 'account_id', '/\A[1-9][0-9]{0,24}\z/')
            || !$this->matches($source, 'campaign_id', '/\A[1-9][0-9]{0,24}\z/')
            || !$this->matches($source, 'currency', '/\A[A-Z]{3}\z/')
            || !$this->matches($source, 'first_day_utc', '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/')
            || !$this->matches($source, 'token_env', '/\A[A-Z_][A-Z0-9_]{0,79}\z/')) {
            throw new LocalizedException(__('The Meta Ads spend source is missing, disabled or invalid.'));
        }
        $this->date($source['first_day_utc']);
        foreach ($sources as $otherName => $other) {
            if ($otherName !== $name && is_array($other) && ($other['enabled'] ?? false) === true
                && ($other['type'] ?? null) === 'meta' && ($other['campaign_id'] ?? null) === $source['campaign_id']) {
                throw new LocalizedException(__('A Meta campaign can be assigned to only one enabled spend source.'));
            }
        }
        return $source;
    }

    private function matches(array $settings, string $field, string $pattern): bool
    {
        return is_string($settings[$field] ?? null) && preg_match($pattern, $settings[$field]) === 1;
    }

    private function date(string $day): DateTimeImmutable
    {
        $date = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $day)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC')) : false;
        if (!$date || $date->format('Y-m-d') !== $day) {
            throw new LocalizedException(__('Enter dates in YYYY-MM-DD format.'));
        }
        return $date;
    }
}
