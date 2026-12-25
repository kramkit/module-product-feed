<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\GoogleInventory;

use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\GoogleAuth;
use KramKit\ProductFeed\Model\Remote\Http;

final class Client
{
    private const ROOT = 'https://merchantapi.googleapis.com/';
    private const PAGE_LIMIT = 8;

    public function __construct(private readonly Http $http, private readonly GoogleAuth $auth)
    {
    }

    public function run(array $connection, string $sku, string $kind, string $location, array $attributes, bool $apply): array
    {
        $token = $this->auth->token($connection);
        $account = 'accounts/' . $connection['account'];
        $product = $connection['language'] . '~' . $connection['label'] . '~' . $sku;
        $encoded = rtrim(strtr(base64_encode($product), '+/', '-_'), '=');
        $parent = $account . '/products/' . $encoded;
        $base = $this->http->json('GET', self::ROOT . 'products/v1/' . $parent, $token, ['timeout' => 6]);
        if (($base['offerId'] ?? null) !== $sku || ($base['contentLanguage'] ?? null) !== $connection['language']
            || ($base['feedLabel'] ?? null) !== $connection['label']
            || ($base['dataSource'] ?? null) !== $account . '/dataSources/' . $connection['source']
        ) {
            throw new Failure('inventory_parent_source_mismatch');
        }

        $collection = $kind === 'local' ? 'localInventories' : 'regionalInventories';
        $scope = [
            'collection' => $collection,
            'url' => self::ROOT . 'inventories/v1/' . $parent . '/' . $collection,
            'location' => $location,
            'location_key' => $kind === 'local' ? 'storeCode' : 'region',
            'attribute_key' => $kind . 'InventoryAttributes',
            'account' => (string)$connection['account'],
            'encoded_name' => $parent . '/' . $collection . '/' . $location,
            'plain_name' => $account . '/products/' . $product . '/' . $collection . '/' . $location,
        ];

        $before = $this->read($scope, $token);
        if ($before !== null && $this->matches($before, $attributes)) {
            return ['status' => 'verified', 'submitted' => false];
        }
        if (!$apply) {
            return ['status' => $before === null ? 'not_found' : 'different', 'submitted' => false];
        }
        if ($before !== null && $this->hasUnmanagedFields($before, $attributes)) {
            throw new Failure('inventory_unmanaged_remote_fields');
        }
        $insert = $this->http->json('POST', $scope['url'] . ':insert', $token, [
            'timeout' => 6,
            'json' => [$scope['location_key'] => $location, $scope['attribute_key'] => $attributes],
        ]);
        $this->assertScope($insert, $scope);
        try {
            $after = $this->read($scope, $token);
        } catch (Failure $error) {
            return ['status' => 'pending_readback', 'submitted' => true, 'code' => $error->reason];
        }
        return [
            'status' => $after !== null && $this->matches($after, $attributes) ? 'verified' : 'pending_readback',
            'submitted' => true,
        ];
    }

    private function read(array $scope, string $token): ?array
    {
        $seen = [];
        $selected = null;
        $query = ['pageSize' => 250];
        for ($page = 0; $page < self::PAGE_LIMIT; $page++) {
            $data = $this->http->json('GET', $scope['url'], $token, ['query' => $query, 'timeout' => 6]);
            $items = array_key_exists($scope['collection'], $data) ? $data[$scope['collection']] : [];
            if (array_diff_key($data, [$scope['collection'] => true, 'nextPageToken' => true])
                || !is_array($items) || !array_is_list($items) || count($items) > $query['pageSize']
            ) {
                throw new Failure('invalid_inventory_list_response');
            }
            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item[$scope['location_key']] ?? null)) {
                    throw new Failure('invalid_inventory_list_response');
                }
                if ($item[$scope['location_key']] !== $scope['location']) {
                    continue;
                }
                $this->assertScope($item, $scope);
                $values = array_key_exists($scope['attribute_key'], $item) ? $item[$scope['attribute_key']] : [];
                if ($selected !== null || !is_array($values) || ($values !== [] && array_is_list($values))) {
                    throw new Failure('invalid_inventory_list_response');
                }
                $selected = $values;
            }
            $next = array_key_exists('nextPageToken', $data) ? $data['nextPageToken'] : '';
            if ($next === '') {
                return $selected;
            }
            if (!is_string($next) || strlen($next) > 4096 || isset($seen[$next])) {
                throw new Failure('invalid_inventory_page_token');
            }
            $seen[$next] = true;
            $query['pageToken'] = $next;
        }
        throw new Failure('inventory_readback_page_limit');
    }

    private function assertScope(array $row, array $scope): void
    {
        $name = $row['name'] ?? null;
        $encoded = $row['base64EncodedName'] ?? null;
        if (($row[$scope['location_key']] ?? null) !== $scope['location']
            || ($row['account'] ?? null) !== $scope['account']
            || ($name !== null && !in_array($name, [$scope['plain_name'], $scope['encoded_name']], true))
            || ($encoded !== null && $encoded !== $scope['encoded_name'])
            || ($name === null && $encoded === null)
        ) {
            throw new Failure('inventory_response_scope_mismatch');
        }
    }

    private function hasUnmanagedFields(array $observed, array $expected): bool
    {
        foreach ($observed as $field => $value) {
            if (!array_key_exists($field, $expected)
                || is_array($value) && (!is_array($expected[$field]) || $this->hasUnmanagedFields($value, $expected[$field]))
            ) {
                return true;
            }
        }
        return false;
    }

    private function matches(array $observed, array $expected): bool
    {
        if (count($observed) !== count($expected)) {
            return false;
        }
        foreach ($expected as $field => $value) {
            $actual = $observed[$field] ?? null;
            if (is_array($value) ? !is_array($actual) || !$this->matches($actual, $value) : $actual !== $value) {
                return false;
            }
        }
        return true;
    }
}
