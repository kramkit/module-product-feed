<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;

class Http
{
    public function __construct(private readonly Client $client)
    {
    }

    public function json(string $method, string $url, ?string $token, array $options = []): array
    {
        $options['headers']['Accept'] = 'application/json';
        $response = $this->request($method, $url, $token, $options);
        if ($response->getStatusCode() === 204 || $method === 'DELETE' && (string)$response->getBody() === '') {
            return [];
        }
        try {
            $result = json_decode((string)$response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Failure('invalid_remote_response', true, true);
        }
        if (!is_array($result)) {
            throw new Failure('invalid_remote_response', true, true);
        }
        if (isset($result['error'])) {
            throw $this->failure($response, $result['error']);
        }
        return $result;
    }

    public function request(
        string $method,
        string $url,
        ?string $token,
        array $options = [],
        array $acceptedStatuses = []
    ): ResponseInterface
    {
        $options['verify'] = true;
        $options['allow_redirects'] = false;
        $options['http_errors'] = false;
        $options['timeout'] ??= 10;
        $options['connect_timeout'] = 4;
        if ($token !== null) {
            if (preg_match('/[^\x21-\x7e]/', $token)) {
                throw new Failure('invalid_credential', false, true);
            }
            $options['headers']['Authorization'] = 'Bearer ' . $token;
        }
        try {
            $response = $this->client->request($method, $url, $options);
        } catch (TransferException) {
            throw new Failure('transport_unavailable', true, true);
        }
        if ($response->getStatusCode() >= 300 && !in_array($response->getStatusCode(), $acceptedStatuses, true)) {
            $data = json_decode($response->getBody()->read(65536), true, 32);
            throw $this->failure($response, $data['error'] ?? null);
        }
        return $response;
    }

    private function failure(ResponseInterface $response, mixed $error): Failure
    {
        $http = $response->getStatusCode();
        $numeric = is_array($error) ? ($error['code'] ?? null) : null;
        $meta = isset($error['type']) && is_numeric($numeric) ? (int)$numeric : null;
        $retry = min(86400, max(0, (int)$response->getHeaderLine('Retry-After')));
        $after = $response->getHeaderLine('Retry-After');
        if ($after !== '' && !ctype_digit($after)) {
            $retry = min(86400, max(0, (int)strtotime($after) - time()));
        }
        $transient = $http >= 500 || in_array($http, [408, 425, 429], true)
            || in_array($meta, [1, 2, 4, 17, 32, 613, 80014], true) || ($error['is_transient'] ?? false) === true;
        $wide = $transient || in_array($http, [401, 403], true) || in_array($meta, [10, 190, 200], true);
        if ($http >= 300 && $http < 400) {
            return new Failure('remote_redirect', false, true, 0, $http);
        }
        return new Failure($meta !== null ? 'meta_' . $meta : 'http_' . $http, $transient, $wide, $retry, $http);
    }
}
