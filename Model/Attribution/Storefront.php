<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Storefront implements ArgumentInterface
{
    public function __construct(private readonly Config $config, private readonly StoreManagerInterface $stores)
    {
    }

    public function options(): ?string
    {
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->stores->getStore();
        $settings = $this->config->store((int)$store->getId());
        if ($settings === null) {
            return null;
        }
        return json_encode(['KramKit_ProductFeed/js/attribution' => [
            'cookie' => $settings['cookie'], 'value' => $settings['value'], 'parameter' => Links::PARAMETER,
            'endpoint' => $store->getUrl('kramkitfeedexport/attribution/capture', [
                '_secure' => true, '_nosid' => true, '_query' => [StoreManagerInterface::PARAM_NAME => $store->getCode()],
            ]),
        ]], JSON_THROW_ON_ERROR);
    }
}
