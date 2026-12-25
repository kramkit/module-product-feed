<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Diagnostics;

use Aws\S3\S3Client;
use Google\Auth\ApplicationDefaultCredentials;
use KramKit\ProductFeed\Model\Enrichment\AiTitles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Exception\LocalizedException;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

class Readiness
{
    public function connection(array $settings): array
    {
        $type = $settings['type'];
        $authentication = match (true) {
            \KramKit\ProductFeed\Model\Marketplace\Registry::supports($type) => 'marketplace_credentials',
            isset($settings['token_env']) && in_array($type, ['google', 'meta', 'https'], true) => 'bearer_token',
            $type === 'google' && isset($settings['refresh_token_env']) => 'oauth_refresh',
            $type === 'google' => 'google_application_default_credentials',
            $type === 's3' => 'aws_credential_chain',
            $type === 'ftps' => 'ftps_password',
            $type === 'sftp' => 'private_key',
            default => 'no_token_configured',
        };
        $issue = match ($authentication) {
            'marketplace_credentials' => $this->available($settings, array_filter(array_keys($settings),
                static fn($key) => str_ends_with((string)$key, '_env'))) ? null
                : __('Check the credential environment variables for this marketplace connection.'),
            'bearer_token' => $this->available($settings, ['token_env'], true) ? null
                : __('Supply a valid bearer token through the configured environment variable.'),
            'oauth_refresh' => $this->available($settings, ['client_id_env', 'client_secret_env', 'refresh_token_env'])
                ? null : __('Supply the OAuth client ID, client secret and refresh token through their configured environment variables.'),
            'google_application_default_credentials' => class_exists(ApplicationDefaultCredentials::class) ? null
                : __('Install the optional google/auth package or configure an explicit Google token or refresh credentials.'),
            'aws_credential_chain' => class_exists(S3Client::class) ? null
                : __('Install the AWS SDK for PHP.'),
            'ftps_password' => $this->available($settings, ['password_env']) ? null
                : __('Supply the FTPS password through its configured environment variable.'),
            'private_key' => $this->sftpIssue($settings),
            default => null,
        };
        $result = [
            'type' => $type,
            'profile_id' => $settings['profile_id'],
            'automatic_delivery' => $settings['automatic'],
            'authentication' => $authentication,
            'status' => $issue === null ? 'configured' : 'needs_attention',
        ];
        if ($issue !== null) {
            $result['next_step'] = (string)$issue;
        } elseif ($authentication === 'google_application_default_credentials') {
            $result['next_step'] = (string)__('Make Google Application Default Credentials available to Magento, then run the opt-in catalog check.');
        } elseif ($authentication === 'aws_credential_chain') {
            $result['next_step'] = (string)__('Check the AWS credential chain and grant PutObject on the configured destination.');
        }
        return $result;
    }

    public function ranking(): array
    {
        try {
            $provider = AiTitles::provider();
        } catch (LocalizedException) {
            return [
                'provider' => 'invalid',
                'status' => 'needs_attention',
                'next_step' => (string)__('Set KRAMKIT_FEED_AI_PROVIDER to merchant or openai.'),
            ];
        }

        if ($provider === 'openai') {
            $issue = match (true) {
                !$this->bearer((string)getenv('KRAMKIT_FEED_OPENAI_KEY')) =>
                    __('Supply a valid dedicated key through KRAMKIT_FEED_OPENAI_KEY.'),
                !preg_match('/\A[a-zA-Z0-9._:-]{1,120}\z/', (string)getenv('KRAMKIT_FEED_OPENAI_MODEL')) =>
                    __('Set KRAMKIT_FEED_OPENAI_MODEL to a model that supports Structured Outputs.'),
                default => null,
            };
            $status = $issue === null ? 'configured' : 'needs_attention';
        } else {
            $url = (string)getenv('KRAMKIT_FEED_AI_URL');
            $token = (string)getenv('KRAMKIT_FEED_AI_TOKEN');
            $parts = parse_url($url);
            $issue = match (true) {
                $url === '' => __('Set KRAMKIT_FEED_AI_URL to enable a merchant ranking service.'),
                !filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
                    || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) =>
                    __('Set KRAMKIT_FEED_AI_URL to an HTTPS URL without embedded credentials, a query or a fragment.'),
                $token !== '' && !$this->bearer($token) =>
                    __('Supply a valid optional bearer token through KRAMKIT_FEED_AI_TOKEN.'),
                default => null,
            };
            $status = $issue === null ? 'configured' : ($url === '' && $token === '' ? 'not_configured' : 'needs_attention');
        }
        $result = ['provider' => $provider, 'status' => $status];
        if ($issue !== null) {
            $result['next_step'] = (string)$issue;
        }
        return $result;
    }

    private function available(array $settings, array $keys, bool $bearer = false): bool
    {
        try {
            foreach ($keys as $key) {
                $value = Connection::secret($settings, $key);
                if ($bearer && !preg_match('/\A[\x21-\x7e]+\z/', $value)) {
                    return false;
                }
            }
        } catch (Failure) {
            return false;
        }
        return true;
    }

    private function bearer(string $value): bool
    {
        return preg_match('/\A[\x21-\x7e]{1,4096}\z/', $value) === 1;
    }

    private function sftpIssue(array $settings): ?\Magento\Framework\Phrase
    {
        if (!class_exists(SFTP::class) || !class_exists(PublicKeyLoader::class)) {
            return __('Install phpseclib to use SFTP delivery.');
        }
        try {
            $file = Connection::secret($settings, 'private_key_env');
        } catch (Failure) {
            return __('Supply the absolute private key file location through its configured environment variable.');
        }
        $info = str_starts_with($file, '/') ? @stat($file) : false;
        if ($info === false || ($info['mode'] & 0170077) !== 0100000
            || $info['size'] > 65536 || !is_readable($file)
        ) {
            return __('Use a readable private key file of at most 64 KiB with permissions restricted to its owner.');
        }
        if (isset($settings['passphrase_env']) && !$this->available($settings, ['passphrase_env'])) {
            return __('Supply the SFTP private key passphrase through its configured environment variable.');
        }
        return null;
    }
}
