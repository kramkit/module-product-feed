<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Catalog;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;

final class Relations
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadata,
        private readonly AttributeValues $attributeValues,
    ) {
    }

    /** @return array<int, array{parent_id: int, parent_count: int}> */
    public function parents(Collection $parents, array $childIds): array
    {
        if ($childIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $links = $this->resource->getTableName('catalog_product_super_link');
        $select = clone $parents->getSelect();
        $select->reset(Select::COLUMNS)
            ->join(['relation' => $links], 'relation.parent_id = e.' . $this->linkField(), [
                'product_id',
                'parent_id' => new \Zend_Db_Expr('MIN(e.entity_id)'),
                'parent_count' => new \Zend_Db_Expr('COUNT(DISTINCT e.entity_id)'),
            ])
            ->where('relation.product_id IN (?)', $childIds)
            ->group('relation.product_id');

        $results = [];
        foreach ($connection->fetchAll($select) as $result) {
            $results[(int) $result['product_id']] = [
                'parent_id' => (int) $result['parent_id'],
                'parent_count' => (int) $result['parent_count'],
            ];
        }

        $unresolvedIds = array_diff($childIds, array_keys($results));
        if ($unresolvedIds !== []) {
            $select = $connection->select()->from($links, ['product_id'])
                ->distinct()
                ->where('product_id IN (?)', $unresolvedIds);
            foreach ($connection->fetchCol($select) as $childId) {
                $results[(int) $childId] = ['parent_id' => 0, 'parent_count' => 0];
            }
        }

        return $results;
    }

    /** @return array<int, list<int>> */
    public function axes(Collection $parents, array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = clone $parents->getSelect();
        $select->reset(Select::COLUMNS)
            ->columns('e.entity_id')
            ->join(
                ['axis' => $this->resource->getTableName('catalog_product_super_attribute')],
                'axis.product_id = e.' . $this->linkField(),
                ['attribute_id']
            )
            ->where('e.entity_id IN (?)', $parentIds)
            ->order(['axis.position ASC', 'axis.attribute_id ASC']);

        $axes = [];
        foreach ($connection->fetchAll($select) as $row) {
            $axes[(int) $row['entity_id']][] = (int) $row['attribute_id'];
        }

        return $axes;
    }

    public function productLink(Product $product): int
    {
        return (int) $product->getData($this->linkField());
    }

    /** @return array<int, array<int, true>> */
    public function assignments(array $attributeSets, array $axisIds): array
    {
        if ($attributeSets === [] || $axisIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('eav_entity_attribute'), ['attribute_set_id', 'attribute_id'])
            ->where('attribute_set_id IN (?)', $attributeSets)
            ->where('attribute_id IN (?)', $axisIds);

        $assignments = [];
        foreach ($connection->fetchAll($select) as $row) {
            $assignments[(int) $row['attribute_set_id']][(int) $row['attribute_id']] = true;
        }

        return $assignments;
    }

    /** @return array<int, int> */
    public function childCounts(Collection $children, array $parentLinks): array
    {
        if ($parentLinks === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $linkField = $this->linkField();
        $invalidAxes = $connection->select()
            ->from(
                ['axis' => $this->resource->getTableName('catalog_product_super_attribute')],
                [new \Zend_Db_Expr('1')]
            )
            ->joinLeft(
                ['assignment' => $this->resource->getTableName('eav_entity_attribute')],
                'assignment.attribute_set_id = e.attribute_set_id AND assignment.attribute_id = axis.attribute_id',
                []
            )
            ->joinLeft(
                ['selection' => $this->resource->getTableName('catalog_product_entity_int')],
                "selection.$linkField = e.$linkField AND selection.attribute_id = axis.attribute_id"
                    . ' AND selection.store_id = 0',
                []
            )
            ->joinLeft(
                ['choice' => $this->resource->getTableName('eav_attribute_option')],
                'choice.attribute_id = axis.attribute_id AND choice.option_id = selection.value',
                []
            )
            ->where('axis.product_id = relation.parent_id')
            ->where('assignment.entity_attribute_id IS NULL OR choice.option_id IS NULL');
        $select = clone $children->getSelect();
        $select->reset(Select::COLUMNS)
            ->join(
                ['relation' => $this->resource->getTableName('catalog_product_super_link')],
                'relation.product_id = e.entity_id',
                ['parent_id', 'child_count' => new \Zend_Db_Expr('COUNT(DISTINCT e.entity_id)')]
            )
            ->where('relation.parent_id IN (?)', $parentLinks)
            ->where('e.required_options = ?', 0)
            ->where('NOT EXISTS (' . $invalidAxes . ')')
            ->group('relation.parent_id');

        return array_map('intval', $connection->fetchPairs($select));
    }

    /**
     * @param array<int, Attribute> $definitions
     * @param array<int, true> $parentAssignments
     * @return array{array<string, string>, array<int, int>, array}
     */
    public function checkAxes(
        array $axes,
        array $definitions,
        array $parentAssignments,
        ?Product $variant,
        array $variantAssignments,
        array $labels,
    ): array {
        $options = [];
        $selections = [];
        $issues = [];
        if ($axes === []) {
            $issues[] = self::issue('error', 'configurable_axes_missing', 'variant_options', (string) __(
                'The configurable product has no variation attributes.'
            ));
        }

        foreach ($axes as $attributeId) {
            $attribute = $definitions[$attributeId] ?? null;
            $field = $attribute === null ? 'variant_options' : (string) $attribute->getAttributeCode();
            if (
                $attribute === null || !$this->attributeValues->isAxis($attribute)
                || !isset($parentAssignments[$attributeId])
            ) {
                $issues[] = self::issue('error', 'configurable_axis_invalid', $field, (string) __(
                    'A variation attribute is unavailable or does not belong to the configurable product attribute set.'
                ));
                continue;
            }

            if ($variant !== null) {
                $option = (string) $variant->getData($field);
                $label = $labels[$field][$option] ?? '';
                if (!isset($variantAssignments[$attributeId]) || !ctype_digit($option) || $label === '') {
                    $issues[] = self::issue('error', 'variant_option_invalid', $field, (string) __(
                        'The variant has no valid option for the variation attribute %1.',
                        $field
                    ));
                    continue;
                }
                $options[$field] = $label;
                $selections[$attributeId] = (int) $option;
            }
        }

        return [$options, $issues === [] ? $selections : [], $issues];
    }

    public static function issue(string $severity, string $code, string $field, string $message): array
    {
        return ['severity' => $severity, 'code' => $code, 'field' => $field, 'message' => $message];
    }

    private function linkField(): string
    {
        return $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
    }
}
