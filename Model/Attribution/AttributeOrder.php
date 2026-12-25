<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Attribution;

use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

class AttributeOrder implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly Consent $consent,
        private readonly Ledger $ledger,
        private readonly Visit $visit,
        private readonly RequestInterface $request,
        private readonly State $state,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        if ($this->config->key() === null) {
            return;
        }
        try {
            $order = $observer->getEvent()->getData('order');
            $quote = $observer->getEvent()->getData('quote');
            if (!$order instanceof Order || !$quote instanceof Quote || $order->getEntityId() !== null
                || !in_array($this->state->getAreaCode(), [Area::AREA_FRONTEND, Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL], true)) {
                return;
            }
            $store = (int)$order->getStoreId();
            $visitor = $this->consent->visitor($store);
            if ($store !== (int)$quote->getStoreId() || $this->config->store($store) === null || $visitor === null
                || !$this->request->isSecure()) {
                return;
            }
            if (!$this->consent->allowed($store, $this->request)) {
                $this->visit->forget($store, $visitor);
                return;
            }
            $products = [];
            foreach ($order->getItems() as $item) {
                $parent = $item->getParentItem();
                if (in_array($item->getProductType(), Line::TYPES, true)
                    && ($parent === null || $parent->getProductType() === 'configurable')) {
                    $products[(int)$item->getProductId()] = true;
                }
            }
            $click = $this->ledger->latest($store, array_keys($products), $visitor, time());
            if ($click !== null) {
                $order->setData('kramkit_feed_profile_id', (int)$click['profile_id']);
                $order->setData('kramkit_feed_product_id', (int)$click['product_id']);
                $order->setData('kramkit_feed_click_at', $click['clicked_at']);
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Product feed attribution could not match the order.', ['type' => $error::class]);
        }
    }
}
