<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

/**
 * Merchandising templates use subsets of the supported destination columns.
 * The stricter data requirements are merchant policies for the chosen use case.
 */
final class Programs
{
    private const DESTINATIONS = [
        'G' => 'google', 'M' => 'meta', 'B' => 'microsoft', 'P' => 'pinterest', 'T' => 'tiktok',
    ];

    /** Destination codes, title, additional requirements, optional fields, merchant guidance. */
    private const COLLECTIONS = [
        'footwear' => [
            'GMBPT', 'Footwear variants', 'item_group_id size color gender age_group brand',
            'size_system material additional_image_link',
            'Group shoes by parent SKU. Map the actual size and color of each sellable pair.',
        ],
        'fit' => [
            'G', 'Apparel sizing and fit', 'size size_system size_type gender age_group color',
            'item_group_id material pattern additional_image_link',
            'Supply the sizing system and fit for every garment, including international size labels.',
        ],
        'fashion' => [
            'PT', 'Fashion collections', 'color size gender age_group product_type',
            'pattern material additional_image_link item_group_id',
            'Carry the store collection path with each garment and validate the four apparel attributes.',
        ],
        'fabric' => [
            'GMBPT', 'Fabric and upholstery', 'pattern material color',
            'item_group_id size product_type additional_image_link',
            'Check the fabric, finish and pattern before publishing upholstery, curtains or linens.',
        ],
        'jewelry' => [
            'GMPT', 'Jewelry and accessories', 'brand material color additional_image_link',
            'size item_group_id product_type lifestyle_image_link',
            'Require material, finish and another view to distinguish visually similar accessories.',
        ],
        'beauty' => [
            'GMBPT', 'Beauty shades', 'item_group_id color brand gtin',
            'size product_type additional_image_link unit_pricing_measure unit_pricing_base_measure',
            'Match each shade to its own barcode and parent selection. Verify the photo against the shade.',
        ],
        'books' => [
            'GMBPT', 'Books by edition', 'gtin condition product_type',
            'brand additional_image_link',
            'Require an ISBN-13 in GTIN for the actual edition and a category path and condition.',
        ],
        'parts' => [
            'GMBPT', 'Replacement parts', 'brand mpn product_type',
            'shipping_weight additional_image_link',
            'Identify replacement parts by manufacturer and exact part number. Put fitment in the description.',
        ],
        'electronics' => [
            'GMBPT', 'Branded electronics', 'brand mpn gtin condition',
            'item_group_id color additional_image_link shipping_weight',
            'Check the model number and barcode of every hardware configuration.',
        ],
        'refurbished' => [
            'GMBPT', 'Refurbished devices', 'condition mpn brand additional_image_link',
            'item_group_id color product_type',
            'Only refurbished offers qualify. Provide a model reference and a second image of the item.',
        ],
        'resale' => [
            'GMBPT', 'Pre-owned inventory', 'condition product_type additional_image_link',
            'material color size',
            'Limit publication to used items with a category and additional condition photographs.',
        ],
        'interiors' => [
            'GMBPT', 'Furniture and interiors', 'product_type material color additional_image_link',
            'size item_group_id pattern lifestyle_image_link shipping_weight',
            'Include store taxonomy, finish and a second view. Map dimensions where supported.',
        ],
        'gallery' => [
            'GMBPT', 'Multi-image creative', 'additional_image_link',
            'item_group_id brand color product_type',
            'Require at least one alternative view and exclude repeated or duplicate main images.',
        ],
        'grouped' => [
            'GMBPT', 'Variant families', 'item_group_id',
            'size color material pattern gender age_group variant_names variant_values additional_image_link',
            'Require a parent ID, distinguishable selections and unique combinations of options in each group.',
        ],
        'sale' => [
            'GMBPT', 'Timed sale', 'sale_price sale_price_effective_date',
            'custom_label_0 product_type item_group_id additional_image_link',
            'Include only discounted offers with an explicit start and end time. Review how the destination applies dates.',
        ],
        'campaign' => [
            'GMBPT', 'Campaign segmentation', 'custom_label_0 custom_label_1 product_type',
            'custom_label_2 custom_label_3 custom_label_4 item_group_id',
            'Set two campaign dimensions such as season and margin band. Include the merchant category path.',
        ],
        'freight' => [
            'GBT', 'Weight-based shipping', 'shipping_weight product_type',
            'additional_image_link item_group_id shipping_label',
            'Check the packaged weight used by carrier rates and the shipping category.',
        ],
        'early' => [
            'G', 'Preorders', 'availability availability_date brand',
            'item_group_id size color additional_image_link',
            'Require a preorder status and a promised availability date. Configure an explicit availability source.',
        ],
        'backorder' => [
            'G', 'Backordered stock', 'availability availability_date mpn',
            'item_group_id shipping_weight',
            'Publish restock dates for backordered references. Confirm fulfillment plans and the part number.',
        ],
        'pack' => [
            'G', 'Merchant multipacks', 'multipack brand',
            'shipping_weight unit_pricing_measure unit_pricing_base_measure',
            'Use the number of identical products combined by the merchant and the price of the complete pack.',
        ],
        'kit' => [
            'G', 'Merchant-assembled kits', 'is_bundle brand mpn',
            'shipping_weight additional_image_link',
            'Require the bundle flag and main product identifiers on a sellable simple kit. Native Magento bundle types are excluded.',
        ],
        'grocery' => [
            'G', 'Grocery by measure', 'gtin unit_pricing_measure unit_pricing_base_measure product_type',
            'multipack shipping_weight additional_image_link',
            'Publish barcoded packages with comparable quantities and a base of the same unit family.',
        ],
        'made_to_order' => [
            'G', 'Made to order', 'min_handling_time max_handling_time product_type',
            'material color size shipping_label',
            'Include a processing window for custom manufacturing. Verify the minimum and maximum business days.',
        ],
        'parcel' => [
            'G', 'Dimensional shipping', 'shipping_length shipping_width shipping_height shipping_weight',
            'shipping_label min_handling_time max_handling_time',
            'Check outer package measurements, consistent units and carrier weight for every parcel.',
        ],
        'dimensions' => [
            'G', 'Product measurements', 'product_length product_width product_height product_weight',
            'material color item_group_id additional_image_link',
            'Publish physical product measurements independently of the shipping box.',
        ],
        'returns' => [
            'G', 'Returns and fulfillment', 'return_policy_label shipping_label',
            'shipping_weight min_handling_time max_handling_time',
            'Map both account-configured policy labels for products with special fulfillment requirements.',
        ],
        'promotion' => [
            'G', 'Promotion matching', 'promotion_id custom_label_0',
            'sale_price_effective_date product_type',
            'Attach the exact promotion identifier and a campaign label to qualifying offers.',
        ],
        'lifestyle' => [
            'G', 'Lifestyle photography', 'lifestyle_image_link additional_image_link product_type',
            'material color item_group_id',
            'Require a lifestyle photo, another product view and a category for rich product presentations.',
        ],
        'video_collection' => [
            'T', 'Video collections', 'video_link item_group_id product_type color',
            'size material additional_image_link',
            'Prepare grouped video ads with the exact product color and merchant collection.',
        ],
        'video_sale' => [
            'T', 'Video sale creative', 'video_link sale_price sale_price_effective_date',
            'custom_label_0 additional_image_link',
            'Tie a video to a dated discount and check that the sale price is below the regular price.',
        ],
        'pins' => [
            'P', 'Named Pin options', 'item_group_id variant_names variant_values',
            'color size material pattern additional_image_link',
            'Require one selected value for each named option on a variant Pin.',
        ],
        'taxonomy' => [
            'GMBP', 'Taxonomy alignment', 'google_product_category product_type',
            'custom_label_0 item_group_id',
            'Keep the destination category and merchant navigation path together to audit category mapping.',
        ],
        'mobile' => [
            'GB', 'Mobile landing pages', 'mobile_link',
            'item_group_id additional_image_link product_type',
            'Include a valid mobile landing page for every desktop URL. Check price parity on both pages.',
        ],
    ];

    /** Sources update a specific set of fields on matching existing IDs. */
    private const SUPPLEMENTS = [
        'inventory' => ['Stock and price updates', 'price availability'],
        'discount' => ['Discount schedule', 'price sale_price sale_price_effective_date'],
        'copy' => ['Titles and descriptions', 'title description'],
        'images' => ['Image replacements', 'image_link additional_image_link'],
        'lifestyle' => ['Lifestyle photos', 'lifestyle_image_link'],
        'taxonomy' => ['Category corrections', 'google_product_category product_type'],
        'barcodes' => ['Verified barcodes', 'gtin brand'],
        'part_numbers' => ['Manufacturer references', 'mpn brand'],
        'options' => ['Apparel attributes', 'color size gender age_group'],
        'sizing' => ['Regional sizing', 'size size_system size_type'],
        'finish' => ['Material and finish', 'material pattern color'],
        'units' => ['Price comparison units', 'unit_pricing_measure unit_pricing_base_measure'],
        'parcel' => ['Carrier dimensions', 'shipping_length shipping_width shipping_height shipping_weight'],
        'measurements' => ['Product dimensions', 'product_length product_width product_height product_weight'],
        'processing' => ['Processing window', 'min_handling_time max_handling_time'],
        'policies' => ['Shipping and return labels', 'shipping_label return_policy_label'],
        'promotions' => ['Promotion assignment', 'promotion_id'],
        'landing' => ['Desktop and mobile links', 'link mobile_link'],
        'cost' => ['Cost of goods for margin reports', 'cost_of_goods_sold'],
        'expiry' => ['Listing expiration', 'expiration_date'],
        'certification' => ['EPREL registration', 'certification'],
    ];

    public static function all(array $core): array
    {
        $result = [];
        foreach (self::COLLECTIONS as $purpose => [$destinations, $title, $extra, $options, $description]) {
            foreach (str_split($destinations) as $code) {
                $key = self::DESTINATIONS[$code];
                $base = $core[$key];
                $required = array_values(array_unique(array_merge($base['required'], explode(' ', $extra))));
                $available = $base['fields'];
                if ($key === 'google') {
                    foreach (explode(' ', $extra . ' ' . $options) as $field) {
                        if (in_array($field, Presets::measurementFields(), true)) {
                            $available[$field] = $field;
                        }
                    }
                }
                $include = array_merge($required, ['condition', 'sale_price', 'brand', 'gtin', 'mpn'], explode(' ', $options));
                if ($key === 'google') {
                    $include[] = 'availability_date';
                }
                $fields = array_intersect_key($available, array_flip($include));
                if (array_diff($required, array_keys($fields))) {
                    throw new \LogicException('Unsupported template fields in ' . $key . '_' . $purpose);
                }
                $result[$key . '_' . $purpose] = array_replace($base, [
                    'label' => $base['label'] . ' · ' . $title,
                    'description' => $description,
                    'required' => $required, 'fields' => $fields, 'base' => $key, 'purpose' => $purpose,
                ]);
            }
        }
        foreach (self::SUPPLEMENTS as $key => [$label, $fields]) {
            $columns = 'id ' . $fields;
            $result['google_patch_' . $key] = Presets::preset(
                'Google supplemental · ' . $label,
                'tsv',
                'Link to a primary feed and match existing offers by ID. Supply ' . implode(', ', explode(' ', $fields))
                . ' for each matching offer.',
                $columns,
                $columns,
                'direct',
                ['tsv'],
                'google'
            ) + ['supplemental' => true, 'purpose' => $key];
        }
        return $result;
    }
}
