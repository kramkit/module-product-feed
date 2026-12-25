<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Promotions;

use DateTimeZone;
use Magento\Customer\Api\GroupExcludedWebsiteRepositoryInterface;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as GroupCollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use Magento\SalesRule\Model\Rule;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Source
{
    private const RULE_FIELDS = [
        'rule_id', 'is_active', 'from_date', 'to_date', 'conditions_serialized', 'actions_serialized', 'product_ids',
        'discount_qty', 'discount_step', 'apply_to_shipping', 'simple_free_shipping', 'simple_action', 'discount_amount',
        'uses_per_customer', 'uses_per_coupon', 'use_auto_generation', 'coupon_type',
    ];

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly TimezoneInterface $timezone,
        private readonly ScopeConfigInterface $config,
        private readonly CollectionFactory $rules,
        private readonly GroupCollectionFactory $groups,
        private readonly GroupExcludedWebsiteRepositoryInterface $excludedGroups
    ) {
    }

    public function scope(string $storeCode, string $destination): array
    {
        $store = $this->stores->getStore($storeCode);
        if (!$store instanceof Store || !$store->getIsActive() || (int)$store->getId() < 1
            || (int)$store->getWebsiteId() < 1 || $store->getCode() !== $storeCode) {
            throw new LocalizedException(__('Choose the code of an active storefront store view.'));
        }
        $storeId = (int)$store->getId();
        $websiteId = (int)$store->getWebsiteId();
        $code = (string)$store->getBaseCurrencyCode();
        $currencies = array_values(array_unique($store->getAvailableCurrencyCodes(true)));
        $excluded = $this->excludedGroups->getAllExcludedWebsites();
        $groupIds = [];
        foreach ($this->groups->create()->getAllIds() as $id) {
            $id = (int)$id;
            if (!in_array($websiteId, array_map('intval', $excluded[$id] ?? []), true)) {
                $groupIds[] = $id;
            }
        }
        sort($groupIds, SORT_NUMERIC);
        return [
            'store_id' => $storeId, 'store_code' => $storeCode, 'website_id' => $websiteId,
            'destination' => $destination, 'currency' => $code, 'public_group_ids' => $groupIds,
            'locale' => (string)$this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId),
            'timezone' => new DateTimeZone((string)$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $storeId)),
            'single_currency' => $currencies === [$code] && $store->getDefaultCurrencyCode() === $code,
        ];
    }

    public function read(array $scope, array $selected, int $after, int $limit): array
    {
        $collection = $this->rules->create();
        $collection->addWebsiteFilter($scope['website_id']);
        $collection->addFieldToFilter('main_table.rule_id', $selected ? ['in' => $selected] : ['gt' => $after]);
        $collection->setOrder('main_table.rule_id', 'ASC');
        $collection->setPageSize($limit);
        $rows = [];
        foreach ($collection as $rule) {
            $rows[(int)$rule->getId()] = $this->readRule($rule, $scope['store_id']);
        }
        return $rows;
    }

    private function readRule(Rule $rule, int $storeId): array
    {
        $data = [];
        foreach (self::RULE_FIELDS as $field) {
            $data[$field] = $rule->getData($field);
        }
        $data['website_ids'] = (array)$rule->getWebsiteIds();
        $data['customer_group_ids'] = (array)$rule->getCustomerGroupIds();
        $data['store_label'] = $rule->getStoreLabel($storeId);
        $data['customer_segments'] = $rule->getData('customer_segment_ids') ?: $rule->getData('customer_segments');
        $data['coupon'] = null;
        if ((int)$data['coupon_type'] === Rule::COUPON_TYPE_SPECIFIC && !(int)$data['use_auto_generation']) {
            $coupon = $rule->getPrimaryCoupon();
            if ($coupon->getId()) {
                $data['coupon'] = $coupon->getData();
            }
        }
        return $data;
    }
}
