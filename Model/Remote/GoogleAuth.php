<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use Google\Auth\ApplicationDefaultCredentials;

class GoogleAuth
{
    private ?array $cached = null;

    public function __construct(private readonly Http $http)
    {
    }

    public function token(array $connection): string
    {
        if (isset($connection['token_env'])) {
            return Connection::secret($connection, 'token_env');
        }
        $key = $connection['name'] . ':' . $connection['fingerprint'];
        if ($this->cached !== null && $this->cached['key'] === $key && $this->cached['expires'] > time()) {
            return $this->cached['token'];
        }
        if (isset($connection['refresh_token_env'])) {
            try {
                $response = $this->http->json('POST', 'https://oauth2.googleapis.com/token', null, ['form_params' => [
                    'grant_type' => 'refresh_token',
                    'client_id' => Connection::secret($connection, 'client_id_env'),
                    'client_secret' => Connection::secret($connection, 'client_secret_env'),
                    'refresh_token' => Connection::secret($connection, 'refresh_token_env'),
                ]]);
            } catch (Failure $failure) {
                throw new Failure('google_oauth_' . $failure->reason, $failure->retryable, true, $failure->retryAfter);
            }
        } else {
            if (!class_exists(ApplicationDefaultCredentials::class)) {
                throw new Failure('google_auth_library_unavailable', false, true);
            }
            try {
                $credentials = ApplicationDefaultCredentials::getCredentials('https://www.googleapis.com/auth/content');
                $response = $credentials->fetchAuthToken();
            } catch (\Throwable) {
                throw new Failure('google_oauth_unavailable', true, true);
            }
        }
        if (!is_string($response['access_token'] ?? null) || $response['access_token'] === '') {
            throw new Failure('invalid_google_oauth_response', true, true);
        }
        $this->cached = [
            'key' => $key,
            'token' => $response['access_token'],
            'expires' => time() + max(0, (int)($response['expires_in'] ?? 300) - 60),
        ];
        return $this->cached['token'];
    }
}
