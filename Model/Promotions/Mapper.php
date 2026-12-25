<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Promotions;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductFeed\Model\Channel\Fields;
use Magento\SalesRule\Api\Data\CouponInterface;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Condition\Address;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine as ProductCombine;

class Mapper
{
    public const DESTINATIONS = ['shopping_ads', 'free_listings'];
    private const ROOT_KEYS = ['type', 'attribute', 'operator', 'value', 'is_value_processed', 'aggregator', 'conditions'];
    private const CONDITION_KEYS = ['type', 'attribute', 'operator', 'value', 'is_value_processed'];
    private const MIN_DISCOUNT = [
        'AUD' => 750, 'BRL' => 2800, 'CAD' => 700, 'EUR' => 450, 'GBP' => 400, 'INR' => 42500,
        'JPY' => 75000, 'KRW' => 700000, 'USD' => 500,
    ];

    public function map(array $rule, array $scope, DateTimeImmutable $now): array
    {
        $id = (int)$rule['rule_id'];
        if (!in_array($scope['website_id'], array_map('intval', $rule['website_ids']), true)) {
            return $this->skip($id, 'outside_website');
        }
        if ((int)$rule['is_active'] !== 1) {
            return $this->skip($id, 'inactive');
        }
        $dates = $this->dates($rule, $scope['timezone'], $now);
        if ($dates === '') {
            return $this->skip($id, 'invalid_or_expired_dates');
        }
        $conditions = $this->tree($rule['conditions_serialized']);
        $actions = $this->tree($rule['actions_serialized']);
        if (!empty($rule['customer_segments']) || $this->hasSegment($conditions) || $this->hasSegment($actions)) {
            return $this->skip($id, 'customer_segment');
        }
        $groups = array_map('intval', $rule['customer_group_ids']);
        if (!in_array(0, $groups, true) || !in_array(0, $scope['public_group_ids'], true)
            || array_diff($scope['public_group_ids'], $groups)) {
            return $this->skip($id, 'restricted_customer_groups');
        }
        if ($conditions === null || $actions === null || !$this->isNativeRoot($conditions, Combine::class)
            || !$this->isNativeRoot($actions, ProductCombine::class)) {
            return $this->skip($id, 'unsupported_rule_tree');
        }
        if (!empty($actions['conditions']) || !empty($rule['product_ids'])) {
            return $this->skip($id, 'product_restrictions');
        }
        if (!$this->unlimited($rule['discount_qty']) || !$this->unlimited($rule['discount_step'])
            || !$this->unlimited($rule['apply_to_shipping']) || !$this->unlimited($rule['simple_free_shipping'])) {
            return $this->skip($id, 'shipping_or_quantity_restrictions');
        }
        $minimum = $this->subtotal($conditions['conditions'] ?? []);
        if ($minimum === null) {
            return $this->skip($id, 'complex_cart_conditions');
        }
        $discount = $this->discount($rule, $scope, $minimum);
        if (is_string($discount)) {
            return $this->skip($id, $discount);
        }
        $coupon = $this->coupon($rule);
        if ($coupon === null) {
            return $this->skip($id, 'unsupported_or_limited_coupon');
        }
        $title = trim((string)$rule['store_label']);
        if ($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title, 'UTF-8') > 60
            || preg_match('/[<>"\p{C}\p{Zl}\p{Zp}]/u', $title) || Fields::isSpreadsheetFormula($title)) {
            return $this->skip($id, 'missing_or_unsafe_store_label');
        }
        if ($coupon !== '' && stripos($title, $coupon) !== false) {
            return $this->skip($id, 'coupon_in_title');
        }
        return ['rule_id' => $id, 'status' => 'candidate', 'row' => [
            'promotion_id' => 'KKSTORE' . $scope['store_id'] . 'RULE' . $id,
            'product_applicability' => 'all_products',
            'offer_type' => $coupon === '' ? 'no_code' : 'generic_code',
            'long_title' => $title,
            'promotion_effective_dates' => $dates,
            'redemption_channel' => 'online',
            'promotion_destination' => $scope['destination'],
            'generic_redemption_code' => $coupon,
        ] + $discount];
    }

    private function dates(array $rule, DateTimeZone $timezone, DateTimeImmutable $now): string
    {
        $from = (string)$rule['from_date'];
        $to = (string)$rule['to_date'];
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to
            || $start > $end || $start->diff($end)->days >= 183) {
            return '';
        }
        $end = $end->setTime(23, 59, 59);
        return $end < $now ? '' : $start->format('Y-m-d\TH:i:sP') . '/' . $end->format('Y-m-d\TH:i:sP');
    }

    private function tree(mixed $serialized): ?array
    {
        if ($serialized === null || $serialized === '') {
            return [];
        }
        if (!is_string($serialized)) {
            return null;
        }
        try {
            $tree = json_decode($serialized, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($tree) ? $tree : null;
    }

    private function hasSegment(?array $node): bool
    {
        $type = is_string($node['type'] ?? null) ? strtolower(str_replace(['\\', '_'], '', $node['type'])) : '';
        $attribute = is_string($node['attribute'] ?? null) ? strtolower(str_replace('_', '', $node['attribute'])) : '';
        if (str_contains($type, 'customersegment') || str_contains($attribute, 'segment')) {
            return true;
        }
        foreach ((array)($node['conditions'] ?? []) as $child) {
            if (is_array($child) && $this->hasSegment($child)) {
                return true;
            }
        }
        return false;
    }

    private function isNativeRoot(array $tree, string $class): bool
    {
        return !$tree || (($tree['type'] ?? null) === $class && ($tree['aggregator'] ?? null) === 'all'
            && in_array($tree['value'] ?? null, [1, '1', true], true)
            && (!isset($tree['attribute']) || $tree['attribute'] === '')
            && (!isset($tree['conditions']) || (is_array($tree['conditions']) && array_is_list($tree['conditions'])))
            && !array_diff(array_keys($tree), self::ROOT_KEYS));
    }

    private function subtotal(array $conditions): ?int
    {
        if (!$conditions) {
            return 0;
        }
        $condition = $conditions[0];
        if (count($conditions) !== 1 || !is_array($condition) || ($condition['type'] ?? null) !== Address::class
            || ($condition['attribute'] ?? null) !== 'base_subtotal' || ($condition['operator'] ?? null) !== '>='
            || array_diff(array_keys($condition), self::CONDITION_KEYS)) {
            return null;
        }
        $cents = $this->cents($condition['value'] ?? null);
        return $cents !== null && $cents >= 100 ? $cents : null;
    }

    private function discount(array $rule, array $scope, int $minimum): array|string
    {
        $action = (string)$rule['simple_action'];
        if (!in_array($action, [Rule::BY_PERCENT_ACTION, Rule::CART_FIXED_ACTION], true)) {
            return 'unsupported_discount_action';
        }
        $amount = $this->cents($rule['discount_amount']);
        $currency = $scope['currency'];
        if (($minimum || $action === Rule::CART_FIXED_ACTION) && (!$scope['single_currency'] || !isset(self::MIN_DISCOUNT[$currency]))) {
            return 'unsupported_checkout_currency';
        }
        if (in_array($currency, ['JPY', 'KRW'], true) && $minimum % 100 !== 0) {
            return 'unsupported_checkout_currency_precision';
        }
        if ($action === Rule::BY_PERCENT_ACTION) {
            if ($amount === null || $amount % 100 !== 0 || $amount < 500 || $amount >= 10000) {
                return 'unsupported_percentage_amount';
            }
        } elseif ($amount === null || $amount < self::MIN_DISCOUNT[$currency] || $minimum <= $amount
            || (in_array($currency, ['JPY', 'KRW'], true) && $amount % 100 !== 0)) {
            return 'unsupported_fixed_amount_or_subtotal';
        }
        return [
            'coupon_value_type' => $action === Rule::BY_PERCENT_ACTION ? 'percent_off' : 'money_off',
            'percent_off' => $action === Rule::BY_PERCENT_ACTION ? (string)intdiv($amount, 100) : '',
            'money_off_amount' => $action === Rule::CART_FIXED_ACTION ? $this->money($amount, $currency) : '',
            'minimum_purchase_amount' => $minimum ? $this->money($minimum, $currency) : '',
        ];
    }

    private function cents(mixed $value): ?int
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/\A(\d{1,8})(?:\.(\d{1,2})0{0,3})?\z/D', (string)$value, $parts)) {
            return null;
        }
        return (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
    }

    private function money(int $amount, string $currency): string
    {
        $value = (string)intdiv($amount, 100);
        if (!in_array($currency, ['JPY', 'KRW'], true)) {
            $value .= '.' . str_pad((string)($amount % 100), 2, '0', STR_PAD_LEFT);
        }
        return $value . ' ' . $currency;
    }

    private function coupon(array $rule): ?string
    {
        if (!$this->unlimited($rule['uses_per_customer']) || !$this->unlimited($rule['uses_per_coupon'])
            || !$this->unlimited($rule['use_auto_generation'])) {
            return null;
        }
        $type = (int)$rule['coupon_type'];
        if ($type === Rule::COUPON_TYPE_NO_COUPON) {
            return '';
        }
        $coupon = $rule['coupon'];
        if ($type !== Rule::COUPON_TYPE_SPECIFIC || $coupon === null
            || (string)($coupon['type'] ?? '') !== (string)CouponInterface::TYPE_MANUAL || !$this->unlimited($coupon['usage_limit'])
            || !$this->unlimited($coupon['usage_per_customer']) || !empty($coupon['expiration_date'])
            || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,19}\z/', (string)$coupon['code'])) {
            return null;
        }
        return (string)$coupon['code'];
    }

    private function unlimited(mixed $value): bool
    {
        return $value === null || $value === '' || (is_numeric($value) && (float)$value === 0.0);
    }

    private function skip(int $id, string $reason): array
    {
        return ['rule_id' => $id, 'status' => 'skipped', 'reason' => $reason];
    }
}
