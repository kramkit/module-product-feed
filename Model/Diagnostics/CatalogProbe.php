<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Diagnostics;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\GoogleAuth;
use KramKit\ProductFeed\Model\Remote\Http;

class CatalogProbe
{
    public function __construct(private readonly Http $http, private readonly GoogleAuth $googleAuth)
    {
    }

    public function check(array $connection): array
    {
        try {
            return match ($connection['type']) {
                'google' => $this->google($connection),
                'meta' => $this->meta($connection),
                default => [
                    'status' => 'unsupported',
                    'next_step' => (string)__('Select a Google or Meta connection for a live catalog check.'),
                ],
            };
        } catch (Failure $failure) {
            $nextStep = match (true) {
                str_starts_with($failure->reason, 'google_oauth_'),
                in_array($failure->reason, ['meta_190', 'credential_unavailable', 'invalid_credential'], true),
                $failure->httpStatus === 401 => __('Check the configured credentials and their expiry.'),
                $failure->httpStatus === 403, in_array($failure->reason, ['meta_10', 'meta_200'], true) =>
                    __('Grant the configured principal access to the account or catalog and check API permissions.'),
                in_array($failure->httpStatus, [400, 404], true) =>
                    __('Check the configured destination, its API settings and the principal’s access.'),
                $failure->retryable => __('Check provider availability, API quota and outbound connectivity, then retry.'),
                default => __('Review the provider’s API settings and access, then retry.'),
            };
            return ['status' => 'failed', 'next_step' => (string)$nextStep];
        }
    }

    private function google(array $connection): array
    {
        $source = 'accounts/' . $connection['account'] . '/dataSources/' . $connection['source'];
        $response = $this->http->json(
            'GET',
            'https://merchantapi.googleapis.com/datasources/v1/' . $source,
            $this->googleAuth->token($connection)
        );
        if (($response['name'] ?? null) !== $source) {
            throw new Failure('invalid_google_data_source_response');
        }

        $product = $response['primaryProductDataSource'] ?? $response['supplementalProductDataSource'] ?? null;
        if (($response['input'] ?? null) !== 'API' || !is_array($product)) {
            return [
                'status' => 'incompatible',
                'next_step' => (string)__('Select an API product data source in Merchant Center.'),
            ];
        }
        if (($product['feedLabel'] ?? $connection['label']) !== $connection['label']
            || ($product['contentLanguage'] ?? $connection['language']) !== $connection['language']
        ) {
            return [
                'status' => 'incompatible',
                'next_step' => (string)__('Match the connection’s feed label and language to the data source.'),
            ];
        }
        return ['status' => 'verified'];
    }

    private function meta(array $connection): array
    {
        $response = $this->http->json(
            'GET',
            'https://graph.facebook.com/' . $connection['version'] . '/' . $connection['catalog'],
            Connection::secret($connection, 'token_env'),
            ['query' => ['fields' => 'id,product_count']]
        );
        if (($response['id'] ?? null) !== $connection['catalog']
            || !is_int($response['product_count'] ?? null) || $response['product_count'] < 0
        ) {
            throw new Failure('invalid_meta_catalog_response');
        }
        return ['status' => 'verified'];
    }
}
