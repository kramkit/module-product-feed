<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;

final class EbayMetadata
{
    private const POLICIES = [
        'fulfillment_policy' => 'fulfillmentPolicyId',
        'payment_policy' => 'paymentPolicyId',
        'return_policy' => 'returnPolicyId',
    ];

    public static function validate(Http $http, string $host, string $token, array $settings, array $plan): ?string
    {
        $offer = $plan['offer'];
        try {
            $location = $http->json('GET', $host . '/sell/inventory/v1/location/' . rawurlencode($offer['merchantLocationKey']), $token);
        } catch (Failure $failure) {
            if ($failure->httpStatus === 404) {
                return 'ebay_location_unavailable';
            }
            throw $failure;
        }
        if (($location['merchantLocationStatus'] ?? null) !== 'ENABLED'
            || ($location['merchantLocationKey'] ?? $offer['merchantLocationKey']) !== $offer['merchantLocationKey']
        ) {
            return 'ebay_location_unavailable';
        }
        foreach (self::POLICIES as $resource => $field) {
            $id = $offer['listingPolicies'][$field];
            try {
                $policy = $http->json('GET', $host . '/sell/account/v1/' . $resource . '/' . $id, $token);
            } catch (Failure $failure) {
                if ($failure->httpStatus === 404) {
                    return 'ebay_' . $resource . '_unavailable';
                }
                throw $failure;
            }
            if (($policy[$field] ?? null) !== $id || ($policy['marketplaceId'] ?? null) !== $plan['marketplace']) {
                return 'ebay_' . $resource . '_mismatch';
            }
            if ($resource === 'fulfillment_policy') {
                foreach ($policy['shippingOptions'] ?? [] as $option) {
                    if (($option['costType'] ?? null) === 'CALCULATED') {
                        return 'ebay_calculated_shipping_unsupported';
                    }
                }
            }
        }

        $locale = ['headers' => ['Accept-Language' => $plan['content_language']]];
        $category = $offer['categoryId'];
        $application = self::taxonomyToken($http, $host, $settings);
        $taxonomy = $host . '/commerce/taxonomy/v1/';
        $tree = $http->json('GET', $taxonomy . 'get_default_category_tree_id', $application, $locale + [
            'query' => ['marketplace_id' => $plan['marketplace']],
        ]);
        $treeId = $tree['categoryTreeId'] ?? null;
        if (!is_string($treeId) || !preg_match('/^[0-9]{1,20}$/D', $treeId)) {
            throw new Failure('invalid_ebay_category_tree_response', true, true);
        }
        try {
            $aspects = $http->json('GET', $taxonomy . 'category_tree/' . $treeId . '/get_item_aspects_for_category',
                $application, $locale + ['query' => ['category_id' => $category]]);
        } catch (Failure $failure) {
            if (in_array($failure->httpStatus, [400, 404], true)) {
                return 'ebay_leaf_category_unavailable';
            }
            throw $failure;
        }
        $problem = self::validateAspects($aspects['aspects'] ?? null, $plan['inventory']['product']['aspects']);
        if ($problem !== null) {
            return $problem;
        }

        $policies = $http->json('GET', $host . '/sell/metadata/v1/marketplace/' . $plan['marketplace'] . '/get_item_condition_policies',
            $token, $locale + ['query' => ['filter' => 'categoryIds:{' . $category . '}']]);
        foreach ($policies['itemConditionPolicies'] ?? [] as $policy) {
            if (($policy['categoryId'] ?? null) !== $category) {
                continue;
            }
            foreach ($policy['itemConditions'] ?? [] as $condition) {
                if (($condition['conditionId'] ?? null) !== $plan['condition_id']) {
                    continue;
                }
                foreach ($condition['conditionDescriptors'] ?? [] as $descriptor) {
                    if (($descriptor['conditionDescriptorConstraint']['usage'] ?? null) === 'REQUIRED') {
                        return 'ebay_condition_descriptors_unsupported';
                    }
                }
                return null;
            }
        }
        return 'ebay_condition_unavailable';
    }

    private static function taxonomyToken(Http $http, string $host, array $settings): string
    {
        $keys = isset($settings['taxonomy_token_env']) ? ['taxonomy_token_env'] : ['client_id_env', 'client_secret_env'];
        foreach ($keys as $key) {
            if (!is_string($settings[$key] ?? null) || !preg_match('/^[A-Z_][A-Z0-9_]{0,79}$/D', $settings[$key])) {
                throw new Failure('invalid_ebay_taxonomy_authentication', false, true);
            }
        }
        if (isset($settings['taxonomy_token_env'])) {
            return Connection::secret($settings, 'taxonomy_token_env');
        }
        $result = $http->json('POST', $host . '/identity/v1/oauth2/token', null, [
            'auth' => [Connection::secret($settings, 'client_id_env'), Connection::secret($settings, 'client_secret_env')],
            'form_params' => ['grant_type' => 'client_credentials', 'scope' => 'https://api.ebay.com/oauth/api_scope'],
        ]);
        if (!is_string($result['access_token'] ?? null) || $result['access_token'] === '') {
            throw new Failure('ebay_taxonomy_oauth_failed', false, true);
        }
        return $result['access_token'];
    }

    private static function validateAspects(mixed $metadata, array $aspects): ?string
    {
        if (!is_array($metadata) || !array_is_list($metadata)) {
            throw new Failure('invalid_ebay_aspects_response', true, true);
        }
        foreach ($metadata as $aspect) {
            $name = $aspect['localizedAspectName'] ?? null;
            $rules = $aspect['aspectConstraint'] ?? null;
            if (!is_string($name) || !is_bool($rules['aspectRequired'] ?? null)) {
                throw new Failure('invalid_ebay_aspects_response', true, true);
            }
            if ($rules['aspectRequired'] && !isset($aspects[$name])) {
                return 'ebay_required_aspect_missing';
            }
            if (!isset($aspects[$name])) {
                continue;
            }
            $values = $aspects[$name];
            if (($rules['itemToAspectCardinality'] ?? null) === 'SINGLE' && count($values) !== 1) {
                return 'ebay_aspect_cardinality';
            }
            foreach ($values as $value) {
                if (isset($rules['aspectMaxLength']) && mb_strlen($value, 'UTF-8') > $rules['aspectMaxLength']) {
                    return 'ebay_aspect_value_invalid';
                }
                if (($rules['aspectMode'] ?? null) === 'SELECTION_ONLY'
                    && !self::isChoice($value, $aspect['aspectValues'] ?? [], $aspects)
                ) {
                    return 'ebay_aspect_value_invalid';
                }
            }
        }
        return null;
    }

    private static function isChoice(string $value, array $options, array $aspects): bool
    {
        foreach ($options as $option) {
            if (($option['localizedValue'] ?? null) !== $value) {
                continue;
            }
            foreach ($option['valueConstraints'] ?? [] as $constraint) {
                $name = $constraint['applicableForLocalizedAspectName'] ?? '';
                $values = $constraint['applicableForLocalizedAspectValues'] ?? [];
                if (!array_intersect($values, $aspects[$name] ?? [])) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }
}
