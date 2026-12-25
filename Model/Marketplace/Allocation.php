<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Marketplace;

use Closure;
use KramKit\ProductFeed\Model\Catalog\Reader;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Read the stock assigned to this website, including reservations and the stock threshold. */
class Allocation
{
    public function __construct(
        private readonly Reader $reader,
        private readonly StoreManagerInterface $stores,
        private readonly GetStockItemConfigurationInterface $configuration,
        private readonly GetProductSalableQtyInterface $quantity
    ) {
    }

    public function forProfile(array $definition): ?Closure
    {
        if (empty($definition['limit_to_salable'])) {
            return null;
        }
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->stores->getStore((int)$definition['store_id']);
        $stock = $this->reader->stockId($store);
        if (!$stock) {
            throw new LocalizedException(__('Resolve the website inventory stock before allocating marketplace quantities.'));
        }
        return function (string $sku, int $cap) use ($stock): ?int {
            if ($cap === 0) {
                return 0;
            }
            try {
                $item = $this->configuration->execute($sku, $stock);
                if (!$item->isManageStock() || $item->getMinQty() < 0) {
                    return null;
                }
                $available = $this->quantity->execute($sku, $stock);
                return is_finite($available) ? (int)max(0, min($cap, floor($available))) : null;
            } catch (LocalizedException) {
                return null;
            }
        };
    }
}
