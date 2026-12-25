<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Block\Adminhtml;

use KramKit\ProductFeed\Model\Builder\Rules;

class Builder extends Dashboard
{
    public function fieldLabel(string $field): string
    {
        return (string)match ($field) {
            'product_length' => __('Product length'),
            'product_width' => __('Product width'),
            'product_height' => __('Product height'),
            'product_weight' => __('Product weight'),
            'shipping_length' => __('Package length'),
            'shipping_width' => __('Package width'),
            'shipping_height' => __('Package height'),
            'shipping_label' => __('Shipping label'),
            'return_policy_label' => __('Return policy label'),
            'min_handling_time' => __('Minimum handling days'),
            'max_handling_time' => __('Maximum handling days'),
            'cost_of_goods_sold' => __('Cost of goods sold'),
            'seller_name' => __('Seller name'),
            'target_countries' => __('Target countries (US, CA, MX)'),
            'additional_image_link' => __('Additional image URL'),
            'mobile_link' => __('Mobile product URL'),
            'availability_date' => __('Availability date'),
            'sale_price_effective_date' => __('Sale price dates'),
            'identifier_exists' => __('Product has identifiers'),
            'adult' => __('Adult content'),
            'multipack' => __('Multipack quantity'),
            'is_bundle' => __('Bundle'),
            'unit_pricing_measure' => __('Unit pricing measure'),
            'unit_pricing_base_measure' => __('Unit pricing base measure'),
            'shipping_weight' => __('Shipping weight'),
            'shipping_cost' => __('Shipping cost'),
            'shipping_time' => __('Shipping time'),
            'quantity' => __('Quantity'),
            'category_id' => __('Channel category ID'),
            'marketplace_id' => __('Marketplace ID'),
            'fulfillment_type' => __('Fulfillment type'),
            'lead_time' => __('Lead time'),
            'vat_rate' => __('VAT rate'),
            'country_of_origin' => __('Country of origin'),
            'size_system' => __('Size system'),
            'size_type' => __('Size type'),
            'energy_efficiency_class' => __('Energy efficiency class'),
            'certification' => __('Certification'),
            'promotion_id' => __('Promotion ID'),
            'product_highlight' => __('Product highlight'),
            'lifestyle_image_link' => __('Lifestyle image URL'),
            'expiration_date' => __('Expiration date'),
            'store_code' => __('Store code'),
            'region_id' => __('Region ID'),
            'pickup_method' => __('Pickup method'),
            'pickup_sla' => __('Pickup service level'),
            'isbn' => __('ISBN'),
            'unit_price' => __('Unit price'),
            'video_link' => __('Video URL'),
            'variant_names' => __('Variant attribute names'),
            'variant_values' => __('Variant attribute values'),
            'delivery_code' => __('Delivery code'),
            'dispatch_time' => __('Dispatch time'),
            'warehouse_id' => __('Warehouse ID'),
            'condition_code' => __('Condition code'),
            'language' => __('Language'),
            'bullet_point' => __('Bullet point'),
            'policy_id' => __('Policy ID'),
            'country' => __('Country'),
            'collection_code' => __('Collection code'),
            default => parent::fieldLabel($field),
        };
    }

    public function builderConfiguration(array $mapping, array $attributes): array
    {
        $fields = [];
        foreach (array_keys($mapping) as $field) {
            $fields[$field] = $this->fieldLabel($field);
        }
        $offer = [];
        foreach (Rules::OFFER_SOURCES as $field) {
            $offer[$field] = $this->fieldLabel($field);
        }
        $product = [
            'sku' => (string)__('SKU'),
            'type' => (string)__('Product type code'),
            'parent_sku' => (string)__('Parent SKU'),
            'effective_price' => (string)__('Effective price'),
        ];

        return [
            'KramKit_ProductFeed/js/builder' => [
                'previewUrl' => $this->getUrl('kramkitfeed/profile/preview'),
                'attributes' => $attributes,
                'fields' => $fields,
                'offerFields' => $offer,
                'productFields' => $product,
                'limits' => [
                    'depth' => Rules::GROUP_DEPTH, 'conditions' => Rules::MAX_CONDITIONS,
                    'transforms' => Rules::MAX_TRANSFORMS, 'parts' => Rules::MAX_PARTS,
                ],
            ],
        ];
    }
}
