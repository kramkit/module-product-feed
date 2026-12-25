<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use KramKit\ProductFeed\Model\Marketplace\Registry;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;

class Connection
{
    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly ?Registry $marketplaces = null
    ) {
    }

    public function all(): array
    {
        $result = [];
        $identities = [];
        foreach ((array)$this->deployment->get('kramkit_feed_remote', []) as $name => $settings) {
            if (is_array($settings) && ($settings['enabled'] ?? false) === false) {
                continue;
            }
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $name) || !is_array($settings)) {
                throw new LocalizedException(__('Invalid remote connection name or configuration.'));
            }
            $profile = filter_var($settings['profile_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$profile || $settings['enabled'] !== true) {
                $this->invalid($name);
            }
            $type = $settings['type'] ?? null;
            $destination = match ($type) {
                'google' => [
                    'account' => $this->field($settings, 'account', '/^[1-9][0-9]{0,24}$/D', $name),
                    'source' => $this->field($settings, 'source', '/^[1-9][0-9]{0,24}$/D', $name),
                    'language' => $this->field($settings, 'language', '/^[a-z]{2}$/D', $name),
                    'label' => $this->field($settings, 'label', '/^[A-Z0-9_-]{1,20}$/D', $name),
                ],
                'meta' => ['catalog' => $this->field($settings, 'catalog', '/^[1-9][0-9]{0,24}$/D', $name)],
                'https' => ['url' => $this->httpsUrl($settings, $name)],
                'ftps' => $this->ftps($settings, $name),
                'sftp' => [
                    'host' => strtolower($this->field($settings, 'host', '/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D', $name)),
                    'port' => (int)$this->field($settings + ['port' => '22'], 'port', '/^[1-9][0-9]{0,4}$/D', $name),
                    'path' => $this->field($settings, 'path', '#^/[A-Za-z0-9_./{}-]{1,900}$#D', $name),
                ],
                's3' => [
                    'bucket' => $this->field($settings, 'bucket', '/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', $name),
                    'key' => $this->field($settings, 'key', '#^[A-Za-z0-9_./{}-]{1,900}$#D', $name),
                ],
                default => $this->marketplace($type, $settings, $name),
            };
            if ($type === 'sftp') {
                $this->field($settings, 'host_fingerprint', '#^SHA256:[a-zA-Z0-9+/]{43}$#D', $name);
                $this->field($settings, 'username', '/^[a-zA-Z0-9_.@-]{1,128}$/D', $name);
                if ($destination['port'] > 65535
                    || !str_contains($destination['path'], '{run}')
                    || str_contains($destination['path'], '/../')
                    || str_ends_with($destination['path'], '/..')
                    || !isset($settings['private_key_env'])
                ) {
                    $this->invalid($name);
                }
            }
            if ($type === 's3') {
                $this->field($settings, 'region', '/^[a-z]{2}(?:-[a-z0-9]+){2,4}-[0-9]$|^[a-z]{2}-[a-z]+-[0-9]$/D', $name);
            }
            if ($type === 'meta') {
                if (!isset($settings['token_env'])) {
                    $this->invalid($name);
                }
                $settings['version'] = $this->field($settings + ['version' => 'v27.0'], 'version', '/^v[2-9][0-9]\.0$/D', $name);
            }
            foreach (['token_env', 'private_key_env', 'passphrase_env', 'client_id_env', 'client_secret_env', 'refresh_token_env'] as $key) {
                if (isset($settings[$key])) {
                    $this->field($settings, $key, '/^[A-Z_][A-Z0-9_]{0,79}$/D', $name);
                }
            }
            if (Registry::supports($type)) {
                $listing = filter_var($settings['listing_profile_id'] ?? $profile, FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]);
                if (!$listing || !is_array($settings['listing'] ?? [])) {
                    $this->invalid($name);
                }
                $settings['listing_profile_id'] = $listing;
            }
            $identity = $destination;
            if ($type === 'google') {
                unset($identity['source']);
            } elseif ($type === 'walmart') {
                // The price is shared across fulfillment nodes.
                unset($identity['ship_node']);
            }
            $identityKey = json_encode([$type, $identity], JSON_THROW_ON_ERROR);
            if (isset($identities[$identityKey])) {
                throw new LocalizedException(__('Remote connections must use distinct destinations.'));
            }
            $identities[$identityKey] = true;
            $result[$name] = $destination + $settings;
            $result[$name]['name'] = $name;
            $result[$name]['profile_id'] = $profile;
            $result[$name]['automatic'] = ($settings['automatic'] ?? false) === true
                && (!Registry::supports($type) || ($settings['allow_writes'] ?? false) === true);
            $result[$name]['fingerprint'] = hash('sha256', json_encode([$type, $destination], JSON_THROW_ON_ERROR));
        }
        return $result;
    }

    private function ftps(array $settings, string $name): array
    {
        try {
            return Ftps::destination($settings);
        } catch (Failure) {
            $this->invalid($name);
        }
    }

    private function marketplace(mixed $type, array $settings, string $name): array
    {
        if (!is_string($type) || !$this->marketplaces || !Registry::supports($type)) {
            $this->invalid($name);
        }
        $account = $this->field($settings, 'account', '/^[A-Za-z0-9_.@-]{1,100}$/D', $name);
        try {
            return ['account' => $account] + $this->marketplaces->get($type)->identity($settings);
        } catch (Failure) {
            $this->invalid($name);
        }
    }

    public static function secret(array $settings, string $key): string
    {
        $value = isset($settings[$key]) ? getenv($settings[$key]) : false;
        if (!is_string($value) || $value === '' || strpbrk($value, "\r\n\0") !== false) {
            throw new Failure('credential_unavailable', false, true);
        }
        return $value;
    }

    private function httpsUrl(array $settings, string $name): string
    {
        $url = $this->field($settings, 'url', '/^https:\/\/[^\s\\\\]{1,1500}$/D', $name);
        $parts = parse_url($url);
        if (!$parts || !isset($parts['host'], $parts['path']) || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !filter_var($url, FILTER_VALIDATE_URL)
        ) {
            $this->invalid($name);
        }
        return $url;
    }

    private function field(array $settings, string $field, string $pattern, string $name): string
    {
        $value = $settings[$field] ?? null;
        if ((!is_string($value) && !is_int($value)) || !preg_match($pattern, (string)$value)) {
            $this->invalid($name);
        }
        return (string)$value;
    }

    private function invalid(string $name): never
    {
        throw new LocalizedException(__('Invalid deployment settings for remote connection "%1".', $name));
    }
}
