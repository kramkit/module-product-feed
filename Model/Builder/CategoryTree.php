<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Builder;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

final class CategoryTree
{
    public function __construct(
        private readonly CollectionFactory $categories,
        private readonly StoreManagerInterface $stores,
    ) {
    }

    /** @return list<array{id: int, parent_id: int, label: string, depth: int}> */
    public function forStore(int $storeId): array
    {
        /** @var \Magento\Store\Model\Store $view */
        $view = $this->stores->getStore($storeId);
        $rootId = (int)$view->getRootCategoryId();
        if ($rootId <= 1) {
            return [];
        }

        $root = '1/' . $rootId;
        $collection = $this->categories->create()
            ->setStoreId($storeId)
            ->addAttributeToSelect('name')
            ->addFieldToFilter([['attribute' => 'path', 'eq' => $root], ['attribute' => 'path', 'like' => $root . '/%']])
            ->setOrder('position', 'ASC')
            ->setOrder('entity_id', 'ASC');

        $byParent = [];
        foreach ($collection as $category) {
            $id = (int)$category->getId();
            $parentId = (int)$category->getParentId();
            $byParent[$parentId][] = [
                'id' => $id,
                'parent_id' => $parentId,
                'label' => (string)($category->getName() ?: $id),
                'depth' => (int)$category->getLevel() - 1,
            ];
        }

        return iterator_to_array($this->branch($byParent, 1), false);
    }

    private function branch(array $byParent, int $parentId): \Generator
    {
        foreach ($byParent[$parentId] ?? [] as $category) {
            yield $category;
            yield from $this->branch($byParent, $category['id']);
        }
    }
}
