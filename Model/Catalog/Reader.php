<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Catalog;

use Magento\Catalog\Model\Indexer\Product\Price\PriceTableResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Indexer\CustomerGroupDimensionProvider;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Indexer\DimensionFactory;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemsDataInterface;
use Magento\Store\Model\Indexer\WebsiteDimensionProvider;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

final class Reader
{
    private const VARIANT_TYPES = [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL];
    private const PRICE_INDEX = 'catalog_product_index_price';

    public function __construct(
        private readonly CollectionFactory $productFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResourceConnection $resource,
        private readonly PriceTableResolver $priceTableResolver,
        private readonly DimensionFactory $dimensionFactory,
        private readonly StockResolverInterface $stockResolver,
        private readonly GetStockItemsDataInterface $stockItems,
        private readonly AttributeValues $attributeValues,
        private readonly Relations $relations,
        private readonly Offer $offer,
    ) {
    }

    /** @return array<string, string> */
    public function attributeOptions(): array
    {
        $options = [];
        foreach ($this->attributeValues->definitions() as $code => $attribute) {
            if ($this->attributeValues->isSelectable($attribute)) {
                $options[$code] = AttributeValues::plain($attribute->getDefaultFrontendLabel()) ?: $code;
            }
        }
        natcasesort($options);

        return $options;
    }

    /**
     * @param list<string> $attributes
     * @return \Generator<int, array>
     */
    public function rows(
        int $storeId,
        array $attributes,
        int $batchSize = 200,
        string $skuFilter = '',
        int $afterId = 0,
        int $galleryLimit = 0,
        bool $secureLinks = false,
        int $imageMaxEdge = 0
    ): \Generator {
        $store = $this->storeManager->getStore($storeId);
        if ($storeId <= 0 || !(int) $store->getWebsiteId()) {
            throw new LocalizedException(__('Select a storefront store view to read products.'));
        }

        $batchSize = max(1, min(1000, $batchSize));
        $definitions = $this->attributeValues->definitions();
        $requested = array_filter(
            array_intersect_key($definitions, array_flip($attributes)),
            $this->attributeValues->isSelectable(...)
        );
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[(int) $definition->getId()] = $definition;
        }
        $labels = [];
        $connection = $this->resource->getConnection();
        $stockId = $this->stockId($store);
        $priceTable = $this->priceTable($store);
        $pricing = $this->offer->pricingContext($store);
        $images = $this->offer->imageDirectory($store, $secureLinks);

        while (true) {
            $base = $this->products($store);
            $page = clone $base->getSelect();
            $page->reset(Select::COLUMNS)
                ->columns(['entity_id', 'type_id'], 'e')
                ->where('e.entity_id > ?', $afterId)
                ->order('e.entity_id ASC')
                ->limit($batchSize);
            if ($skuFilter !== '') {
                $page->where('e.sku = ?', $skuFilter);
            }
            $candidates = $connection->fetchPairs($page);
            if ($candidates === []) {
                return;
            }
            $pageIds = array_keys($candidates);
            $afterId = (int) end($pageIds);

            $parents = $this->products($store)
                ->addAttributeToFilter('type_id', Configurable::TYPE_CODE)
                ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
            $links = $this->relations->parents(
                $parents,
                array_keys(array_intersect($candidates, self::VARIANT_TYPES))
            );
            $configurableIds = array_keys(array_filter(
                $candidates,
                static fn (string $type): bool => $type === Configurable::TYPE_CODE
            ));
            $parentIds = array_unique(array_merge($configurableIds, array_filter(array_column($links, 'parent_id'))));
            $axes = $this->relations->axes($base, $parentIds);
            $axisIds = array_unique(array_merge([], ...array_values($axes)));
            $detailAttributes = $requested;
            foreach ($axisIds as $axisId) {
                $attribute = $byId[$axisId] ?? null;
                if ($attribute !== null && $this->attributeValues->isAxis($attribute)) {
                    $detailAttributes[(string) $attribute->getAttributeCode()] = $attribute;
                }
            }
            foreach ($detailAttributes as $code => $attribute) {
                if ($attribute->usesSource() && !isset($labels[$code])) {
                    $labels[$code] = $this->attributeValues->optionLabels($attribute, $storeId);
                }
            }

            $details = $this->details(
                $base,
                array_unique(array_merge($pageIds, $parentIds)),
                array_keys($detailAttributes),
                $priceTable,
                (int) $store->getWebsiteId(),
                $galleryLimit > 0
            );
            $rewrites = $this->rewrites($storeId, array_keys($details));
            $assignments = $this->relations->assignments(
                array_unique(array_map(
                    static fn (Product $product): int => (int) $product->getAttributeSetId(),
                    $details
                )),
                $axisIds
            );
            $configurableLinks = [];
            foreach ($configurableIds as $id) {
                if (isset($details[$id]) && !empty($axes[$id])) {
                    $configurableLinks[] = $this->relations->productLink($details[$id]);
                }
            }
            $counts = $this->relations->childCounts(
                $this->products($store)->addAttributeToFilter('type_id', ['in' => self::VARIANT_TYPES]),
                $configurableLinks
            );
            $salable = $this->salability($stockId, array_map(
                static fn (Product $product): string => (string) $product->getSku(),
                $details
            ));

            // Cache repeated parent data within this page only.
            $productValues = [];
            $imageLinks = [];
            foreach ($details as $id => $product) {
                $productValues[$id] = $this->attributeValues->forProduct($product, $requested, $labels);
                $imageLinks[$id] = $this->offer->image($store, $images, $product, $secureLinks, $imageMaxEdge);
            }

            foreach ($pageIds as $id) {
                if (!isset($details[$id])) {
                    continue;
                }

                $product = $details[$id];
                $sku = (string) $product->getSku();
                $type = (string) $product->getTypeId();
                $isVisible = (int) $product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE;
                $parentId = $links[$id]['parent_id'] ?? 0;
                $parent = $details[$parentId] ?? null;
                if ($parent !== null && (int) $parent->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
                    $parent = null;
                }
                $issues = [];
                $options = [];
                $selections = [];
                if ($type === Configurable::TYPE_CODE || $parent !== null) {
                    $configurable = $parent ?? $product;
                    [$options, $selections, $issues] = $this->relations->checkAxes(
                        $axes[(int) $configurable->getId()] ?? [],
                        $byId,
                        $assignments[(int) $configurable->getAttributeSetId()] ?? [],
                        $parent !== null ? $product : null,
                        $assignments[(int) $product->getAttributeSetId()] ?? [],
                        $labels
                    );
                }

                if (($links[$id]['parent_count'] ?? 0) > 1) {
                    $issues[] = Relations::issue(
                        'warning',
                        'multiple_configurable_parents',
                        'item_group_id',
                        (string)__('Several parents match. The parent with the lowest ID was selected.')
                    );
                }
                if (isset($links[$id]) && $parent === null) {
                    $issues[] = Relations::issue(
                        $isVisible ? 'warning' : 'error',
                        'configurable_parent_unavailable',
                        'item_group_id',
                        (string) __('The assigned configurable parent is unavailable in the selected storefront.')
                    );
                }
                if ($parent !== null && (int) $product->getData('required_options') !== 0) {
                    $selections = [];
                    $issues[] = Relations::issue('error', 'variant_required_options', 'variant_options', (string) __(
                        'Required custom options prevent ordering through this parent.'
                    ));
                }

                [$price, $salePrice] = $this->offer->prices($product, $pricing);
                $destinationId = $parent !== null ? $parentId : (int) $id;
                yield [
                    'entity_id' => (int) $id,
                    'sku' => $sku,
                    'type' => $type,
                    'visible' => $isVisible,
                    'attributes' => $productValues[$id],
                    'price' => $price,
                    'sale_price' => $salePrice,
                    'link' => $this->offer->link($store, $destinationId, $rewrites[$destinationId] ?? '', $selections, $secureLinks),
                    'image_link' => $imageLinks[$id],
                    'gallery' => $galleryLimit > 0 ? $this->offer->gallery(
                        $store, $images, $product, $imageLinks[$id] ?: ($imageLinks[$parentId] ?? ''), $galleryLimit, $secureLinks, $imageMaxEdge
                    ) : [],
                    'salable' => $salable[$sku] ?? null,
                    'category_ids' => array_map('intval', $product->getCategoryIds()),
                    'parent_id' => $parent !== null ? $parentId : 0,
                    'parent_sku' => $parent !== null ? (string) $parent->getSku() : '',
                    'parent_attributes' => $parent !== null ? $productValues[$parentId] : [],
                    'parent_image_link' => $parent !== null ? $imageLinks[$parentId] : '',
                    'parent_category_ids' => $parent !== null ? array_map('intval', $parent->getCategoryIds()) : [],
                    'variant_options' => $options,
                    'child_count' => $type === Configurable::TYPE_CODE
                        ? ($counts[$this->relations->productLink($product)] ?? 0)
                        : 0,
                    'issues' => $issues,
                ];
            }

            if (count($pageIds) < $batchSize) {
                return;
            }
        }
    }

    public function products(Store $store): Collection
    {
        $collection = $this->productFactory->create();
        $collection->setStoreId((int) $store->getId())
            ->addWebsiteFilter([(int) $store->getWebsiteId()])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED);

        return $collection;
    }

    /** @return array<int, Product> */
    private function details(Collection $products, array $ids, array $codes, string $priceTable, int $websiteId, bool $gallery): array
    {
        $products->addAttributeToSelect(array_unique(array_merge($codes, ['visibility', 'image'])))
            ->addAttributeToFilter('entity_id', ['in' => $ids]);
        $products->getSelect()->joinLeft(
            ['feed_price' => $priceTable],
            'feed_price.entity_id = e.entity_id AND feed_price.customer_group_id = ' . GroupInterface::NOT_LOGGED_IN_ID
                . ' AND feed_price.website_id = ' . $websiteId,
            [
                'feed_regular_price' => 'price',
                'feed_final_price' => 'final_price',
                'feed_tax_class_id' => 'tax_class_id',
            ]
        );
        $products->load();
        $products->addCategoryIds();
        if ($gallery) {
            $products->addMediaGalleryData();
        }

        /** @var array<int, Product> $items */
        $items = $products->getItems();
        return $items;
    }

    public function priceTable(Store $store): string
    {
        return $this->priceTableResolver->resolve(self::PRICE_INDEX, [
            $this->dimensionFactory->create(
                CustomerGroupDimensionProvider::DIMENSION_NAME,
                (string) GroupInterface::NOT_LOGGED_IN_ID
            ),
            $this->dimensionFactory->create(WebsiteDimensionProvider::DIMENSION_NAME, (string) $store->getWebsiteId()),
        ]);
    }

    /** @return array<int, string> */
    private function rewrites(int $storeId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName('url_rewrite'), [
            'entity_id',
            'request_path' => new \Zend_Db_Expr('MIN(request_path)'),
        ])->where('entity_type = ?', 'product')
            ->where('store_id = ?', $storeId)
            ->where('redirect_type = ?', 0)
            ->where('entity_id IN (?)', $ids)
            ->where("target_path = CONCAT('catalog/product/view/id/', entity_id)")
            ->group('entity_id');

        return $connection->fetchPairs($select);
    }

    public function stockId(Store $store): ?int
    {
        try {
            return (int) $this->stockResolver->execute(
                SalesChannelInterface::TYPE_WEBSITE,
                (string) $this->storeManager->getWebsite((int) $store->getWebsiteId())->getCode()
            )->getStockId();
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /** @return array<string, bool> */
    public function salability(?int $stockId, array $skus): array
    {
        if ($stockId === null || $skus === []) {
            return [];
        }

        try {
            $stock = $this->stockItems->execute(array_values($skus), $stockId) ?? [];
        } catch (LocalizedException) {
            return [];
        }

        $result = [];
        foreach ($stock as $sku => $item) {
            if (isset($item[GetStockItemsDataInterface::IS_SALABLE])) {
                $result[$sku] = (bool) $item[GetStockItemsDataInterface::IS_SALABLE];
            }
        }

        return $result;
    }
}
