<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;

final class AttributeValues
{
    private const STANDARD_ATTRIBUTES = [
        'name', 'description', 'short_description', 'manufacturer', 'color', 'weight',
    ];

    private const TEXT_INPUTS = ['text', 'textarea', 'select', 'multiselect', 'boolean'];

    public function __construct(private readonly CollectionFactory $attributeFactory)
    {
    }

    /** @return array<string, Attribute> */
    public function definitions(): array
    {
        $definitions = [];
        foreach ($this->attributeFactory->create() as $attribute) {
            $definitions[(string) $attribute->getAttributeCode()] = $attribute;
        }

        return $definitions;
    }

    public function isSelectable(Attribute $attribute): bool
    {
        if (in_array($attribute->getAttributeCode(), self::STANDARD_ATTRIBUTES, true)) {
            return true;
        }

        $identifier = in_array($attribute->getAttributeCode(), ['gtin', 'ean', 'upc', 'mpn', 'barcode', 'isbn'], true);
        return $attribute->getIsUserDefined()
            && $attribute->getIsVisible()
            && in_array($attribute->getFrontendInput(), self::TEXT_INPUTS, true)
            && ($identifier || $attribute->getIsVisibleOnFront()
                || $attribute->getUsedInProductListing()
                || $attribute->getIsFilterable()
                || $attribute->getIsFilterableInSearch());
    }

    public function isAxis(Attribute $attribute): bool
    {
        return $attribute->getFrontendInput() === 'select'
            && $attribute->getBackendType() === 'int'
            && (int) $attribute->getIsGlobal() === ScopedAttributeInterface::SCOPE_GLOBAL
            && $attribute->getIsVisible()
            && $attribute->getIsUserDefined();
    }

    /**
     * @param array<string, Attribute> $definitions
     * @param array<string, array<string, string>> $optionLabels
     * @return array<string, string>
     */
    public function forProduct(Product $product, array $definitions, array $optionLabels): array
    {
        $values = [];
        foreach ($definitions as $code => $attribute) {
            $value = $product->getData($code);
            if (!$attribute->usesSource()) {
                $values[$code] = self::plain($value);
                continue;
            }

            $labels = [];
            foreach (is_array($value) ? $value : explode(',', (string) $value) as $option) {
                $label = $optionLabels[$code][trim((string) $option)] ?? '';
                if ($label !== '') {
                    $labels[] = $label;
                }
            }
            $values[$code] = implode(', ', $labels);
        }

        return $values;
    }

    /** @return array<string, string> */
    public function optionLabels(Attribute $attribute, int $storeId): array
    {
        $attribute->setData('store_id', $storeId);
        return $this->flattenOptions($attribute->getSource()->getAllOptions());
    }

    /** @return array<string, string> */
    private function flattenOptions(array $options): array
    {
        $labels = [];
        foreach ($options as $option) {
            $value = $option['value'] ?? '';
            if (is_array($value)) {
                $labels += $this->flattenOptions($value);
            } elseif ($value !== '') {
                $labels[(string) $value] = self::plain($option['label'] ?? '');
            }
        }

        return $labels;
    }

    public static function plain(mixed $value): string
    {
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            return '';
        }

        $text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $text = (string) preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $text);
        $block = '~</?(?:address|article|br|div|h[1-6]|hr|li|p|section|td|th|tr)\b[^>]*>~i';
        $text = (string) preg_replace($block, ' ', $text);
        $text = (string) preg_replace('/\{\{.*?\}\}/s', ' ', $text);
        $text = strip_tags($text);

        return trim((string) preg_replace('/[\p{Z}\s\p{Cc}]+/u', ' ', $text));
    }
}
