<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Listing;

use KramKit\ProductFeed\Model\Marketplace\Ebay as Connection;
use KramKit\ProductFeed\Model\Marketplace\Offer;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Http;

final class Ebay implements Provider
{
    public function __construct(private readonly Http $http, private readonly Connection $connection)
    {
    }

    public function plan(array $settings, array $row): array
    {
        return EbayPlan::build($this->connection, $settings, $row);
    }

    public function check(array $settings, array $plan): array
    {
        $api = $this->session($settings, $plan);
        $problem = $this->unowned($api, $plan['sku']);
        if ($problem !== null) {
            return $this->result('conflict', $problem);
        }
        $problem = $this->metadata($api, $settings, $plan);
        return $problem === null ? $this->result('ready', 'ebay_ready') : $this->result('rejected', $problem);
    }

    public function advance(array $settings, array $plan, array $receipt): array
    {
        $api = $this->session($settings, $plan);
        $step = $receipt['step'] ?? '';
        if (!empty($receipt['interrupted'])) {
            return $this->result('unconfirmed', 'ebay_interrupted_advance', $receipt);
        }
        switch ($step) {
            case '':
                if ($receipt !== []) {
                    throw new Failure('invalid_ebay_listing_receipt');
                }
                $problem = $this->metadata($api, $settings, $plan);
                if ($problem !== null) {
                    return $this->result('rejected', $problem);
                }
                $problem = $this->unowned($api, $plan['sku']);
                if ($problem !== null) {
                    return $this->result('conflict', $problem);
                }
                return $this->mutate($api, $plan, [], 'inventory', 'PUT', 'inventory_item/' . rawurlencode($plan['sku']),
                    [200, 201, 204], $plan['inventory']);

            case 'inventory_verified':
                $problem = $this->inventoryProblem($api, $plan, $receipt);
                if ($problem !== null) {
                    return $problem;
                }
                if ($this->hasOffers($api->offers($plan['sku']))) {
                    return $this->result('conflict', 'ebay_offer_exists', $receipt);
                }
                return $this->mutate($api, $plan, $receipt, 'offer', 'POST', 'offer', [201], $plan['offer'], 'offerId', 'offer_id');

            case 'offer_verified':
                $problem = $this->metadata($api, $settings, $plan);
                if ($problem !== null) {
                    return $this->result('rejected', $problem, $receipt);
                }
                $problem = $this->inventoryProblem($api, $plan, $receipt);
                if ($problem !== null) {
                    return $problem;
                }
                $read = $this->inspectOffer($api, $plan, $receipt, false);
                if ($read['state'] !== 'action_required') {
                    return $read;
                }
                return $this->mutate($api, $plan, $receipt, 'publish', 'POST', 'offer/' . $receipt['offer_id'] . '/publish',
                    [200], null, 'listingId', 'listing_id');

            case 'publish_acknowledged':
            case 'active':
                return $this->result('pending', 'ebay_listing_read_pending', $receipt);

            case 'publish_uncertain':
                return $this->result('unconfirmed', 'ebay_listing_read_pending', $receipt);

            default:
                return $this->readStatus($api, $plan, $receipt);
        }
    }

    public function observe(array $settings, array $plan, array $receipt): array
    {
        return $this->readStatus($this->session($settings, $plan), $plan, $receipt);
    }

    private function readStatus(EbayApi $api, array $plan, array $receipt): array
    {
        $step = $receipt['step'] ?? '';
        if (!empty($receipt['interrupted'])) {
            $step = match ($step) {
                '' => 'inventory_uncertain',
                'inventory_verified' => 'offer_uncertain',
                'offer_verified' => 'publish_uncertain',
                default => $step,
            };
            unset($receipt['interrupted']);
            $receipt['step'] = $step;
        }
        switch ($step) {
            case '':
            case 'inventory_uncertain':
            case 'offer_uncertain':
                $inventory = $api->inventory($plan['sku']);
                $offers = $api->offers($plan['sku']);
                $code = $this->hasOffers($offers) ? 'ebay_offer_ownership_unconfirmed'
                    : ($inventory !== null ? 'ebay_inventory_or_offer_unconfirmed' : 'ebay_creation_unconfirmed');
                return $this->result('unconfirmed', $code, $receipt ?: ['step' => 'inventory_uncertain']);

            case 'inventory_acknowledged':
            case 'inventory_verified':
                $problem = $this->inventoryProblem($api, $plan, $receipt);
                if ($problem !== null) {
                    return $problem;
                }
                if ($this->hasOffers($api->offers($plan['sku']))) {
                    return $this->result('conflict', 'ebay_offer_exists', $receipt);
                }
                $receipt['step'] = 'inventory_verified';
                return $this->result('action_required', 'ebay_create_offer_next', $receipt);

            case 'offer_acknowledged':
            case 'offer_verified':
                return $this->inspectOffer($api, $plan, $receipt, false);

            case 'publish_acknowledged':
            case 'publish_uncertain':
            case 'active':
                return $this->inspectOffer($api, $plan, $receipt, true);

            case 'inventory_rejected':
            case 'offer_rejected':
            case 'publish_rejected':
                return $this->result('rejected', $receipt['error_code'], $receipt);

            default:
                throw new Failure('invalid_ebay_listing_receipt');
        }
    }

    private function mutate(
        EbayApi $api,
        array $plan,
        array $receipt,
        string $stage,
        string $method,
        string $resource,
        array $statuses,
        ?array $payload,
        ?string $remoteKey = null,
        ?string $receiptKey = null
    ): array {
        try {
            $response = $api->write($method, $resource, $plan['content_language'], $statuses, $payload);
        } catch (Failure $failure) {
            if (!$failure->retryable && !in_array($failure->httpStatus, [409, 425], true)) {
                throw $failure;
            }
            $receipt['step'] = $stage . '_uncertain';
            return $this->result('unconfirmed', 'ebay_' . $stage . '_unconfirmed', $receipt);
        }
        if (isset($response['error_id'])) {
            $receipt['step'] = $stage . '_rejected';
            $receipt['error_code'] = 'ebay_rejected_' . $response['error_id'];
            return $this->result('rejected', $receipt['error_code'], $receipt);
        }
        if ($remoteKey !== null) {
            $id = $response['data'][$remoteKey] ?? null;
            if (!EbayApi::isId($id)) {
                $receipt['step'] = $stage . '_uncertain';
                return $this->result('unconfirmed', 'ebay_' . $stage . '_unconfirmed', $receipt);
            }
            $receipt[$receiptKey] = $id;
        }
        $receipt['step'] = $stage . '_acknowledged';
        return $this->result('pending', 'ebay_' . $stage . '_acknowledged', $receipt);
    }

    private function inspectOffer(EbayApi $api, array $plan, array $receipt, bool $publishing): array
    {
        $offerId = $receipt['offer_id'] ?? null;
        if (!EbayApi::isId($offerId)) {
            throw new Failure('invalid_ebay_listing_receipt');
        }
        $offers = $api->offers($plan['sku']);
        if (count($offers['offers']) > 1 || $offers['more']
            || (isset($offers['offers'][0]) && $offers['offers'][0]['offerId'] !== $offerId)
        ) {
            return $this->result('conflict', 'ebay_unowned_offer_exists', $receipt);
        }
        $offer = $api->offer($offerId);
        if ($offer === null) {
            return $this->result('pending', 'ebay_offer_read_pending', $receipt);
        }
        if (!$this->matchesOffer($offer, $plan, $offerId)) {
            return $this->result('conflict', 'ebay_offer_read_mismatch', $receipt);
        }
        $status = $offer['status'] ?? null;
        if (!$publishing && $status === 'UNPUBLISHED' && $this->hasOffers($offers)) {
            $receipt['step'] = 'offer_verified';
            return $this->result('action_required', 'ebay_publish_offer_next', $receipt);
        }
        if (!$publishing && $status === 'PUBLISHED') {
            return $this->result('conflict', 'ebay_offer_published_externally', $receipt);
        }
        $listing = $offer['listing'] ?? [];
        $listingId = $listing['listingId'] ?? null;
        if (isset($receipt['listing_id']) && EbayApi::isId($listingId) && $receipt['listing_id'] !== $listingId) {
            return $this->result('conflict', 'ebay_listing_read_mismatch', $receipt);
        }
        if ($publishing && $status === 'PUBLISHED' && EbayApi::isId($listingId)
            && ($listing['listingStatus'] ?? null) === 'ACTIVE' && ($listing['listingOnHold'] ?? false) === false
        ) {
            $receipt['step'] = 'active';
            $receipt['listing_id'] = $listingId;
            return $this->result('active', 'ebay_listing_active', $receipt);
        }
        if ($publishing && (($listing['listingOnHold'] ?? false) === true || ($listing['listingStatus'] ?? null) === 'ENDED')) {
            return $this->result('rejected', 'ebay_listing_not_active', $receipt);
        }
        $state = ($receipt['step'] ?? null) === 'publish_uncertain' ? 'unconfirmed' : 'pending';
        return $this->result($state, 'ebay_listing_read_pending', $receipt);
    }

    private function matchesOffer(array $offer, array $plan, string $offerId): bool
    {
        if (($offer['offerId'] ?? null) !== $offerId) {
            return false;
        }
        foreach (['sku', 'marketplaceId', 'format', 'categoryId', 'merchantLocationKey'] as $field) {
            if (($offer[$field] ?? null) !== $plan['offer'][$field]) {
                return false;
            }
        }
        foreach ($plan['offer']['listingPolicies'] as $key => $id) {
            if (($offer['listingPolicies'][$key] ?? null) !== $id) {
                return false;
            }
        }
        $price = $offer['pricingSummary']['price'] ?? [];
        return Offer::money($price['value'] ?? null, $price['currency'] ?? null) === $plan['price']
            && Offer::quantity($offer['availableQuantity'] ?? null) === $plan['quantity']
            && ($offer['listingDuration'] ?? null) === $plan['offer']['listingDuration']
            && ($offer['includeCatalogProductDetails'] ?? null) === false
            && $this->sameDescription($offer['listingDescription'] ?? null, $plan['offer']['listingDescription']);
    }

    private function inventoryProblem(EbayApi $api, array $plan, array $receipt): ?array
    {
        $inventory = $api->inventory($plan['sku']);
        if ($inventory === null) {
            return $this->result('pending', 'ebay_inventory_read_pending', $receipt);
        }
        $expected = $plan['inventory'];
        if (($inventory['sku'] ?? null) !== $plan['sku'] || !empty($inventory['groupIds']) || !empty($inventory['inventoryItemGroupKeys'])
            || ($inventory['condition'] ?? null) !== $expected['condition']
            || ($inventory['conditionDescription'] ?? '') !== ($expected['conditionDescription'] ?? '')
            || Offer::quantity($inventory['availability']['shipToLocationAvailability']['quantity'] ?? null) !== $plan['quantity']
            || !is_array($inventory['product'] ?? null) || !$this->matchesProduct($inventory['product'], $expected['product'])
        ) {
            return $this->result('conflict', 'ebay_inventory_read_mismatch', $receipt);
        }
        return null;
    }

    private function matchesProduct(array $product, array $expected): bool
    {
        foreach ($expected as $field => $value) {
            if ($field === 'aspects') {
                foreach ($value as $name => $values) {
                    $read = $product['aspects'][$name] ?? [];
                    if (!is_array($read)) {
                        return false;
                    }
                    sort($read, SORT_STRING);
                    if ($read !== $values) {
                        return false;
                    }
                }
            } elseif ($field === 'description' ? !$this->sameDescription($product[$field] ?? null, $value)
                : ($product[$field] ?? null) !== $value
            ) {
                return false;
            }
        }
        return true;
    }

    private function sameDescription(mixed $remote, string $expected): bool
    {
        return is_string($remote) && html_entity_decode($remote, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            === html_entity_decode($expected, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function session(array $settings, array $plan): EbayApi
    {
        foreach ($this->connection->identity($settings) as $key => $value) {
            if (($plan[$key] ?? null) !== $value) {
                throw new Failure('ebay_listing_binding_mismatch', false, true);
            }
        }
        return new EbayApi($this->http, $this->connection->host($settings), $this->connection->token($settings, true));
    }

    private function metadata(EbayApi $api, array $settings, array $plan): ?string
    {
        return EbayMetadata::validate($this->http, $api->host, $api->token, $settings, $plan);
    }

    private function unowned(EbayApi $api, string $sku): ?string
    {
        if ($this->hasOffers($api->offers($sku))) {
            return 'ebay_offer_exists';
        }
        return $api->inventory($sku) === null ? null : 'ebay_inventory_exists';
    }

    private function hasOffers(array $search): bool
    {
        return $search['more'] || $search['offers'] !== [];
    }

    private function result(string $state, string $code, array $receipt = []): array
    {
        return ['state' => $state, 'code' => $code, 'receipt' => $receipt];
    }
}
