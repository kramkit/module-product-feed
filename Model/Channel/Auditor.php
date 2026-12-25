<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

final class Auditor
{
    /**
     * @return list<array{severity: string, code: string, field: string, message: string}>
     */
    public function inspect(
        array $row,
        string $channel,
        string $layout = '',
        ?string $format = null,
        ?array &$valid = null
    ): array {
        $preset = Presets::get($channel);
        $fields = $layout === '' && $format === null
            ? $preset['fields']
            : Layout::resolve($channel, $format ?? $preset['format'], $layout)['fields'];
        $findings = [];
        $valid = [];

        foreach ($fields as $field => $_) {
            if (($row[$field] ?? '') === '' && !in_array($field, $preset['required'], true)) {
                continue;
            }
            $code = Fields::invalidReason($field, $channel, $row);
            if ($code !== null) {
                $severity = Fields::isRequired($field, $channel)
                    || in_array($field, ['gtin', 'isbn', 'condition', 'item_group_id', 'sale_price', 'identifier_exists'], true)
                    ? 'error' : 'warning';
                $findings[] = $this->finding($severity, $code, $field, $this->message($code, $field, $channel));
                continue;
            }

            $value = $row[$field] ?? '';
            if (Fields::isBlank($value)) {
                continue;
            }

            $valid[$field] = $value;
            if (($format === null || in_array($format, ['csv', 'tsv'], true)) && Fields::isSpreadsheetFormula($value)) {
                $findings[] = $this->finding(
                    'warning',
                    'csv_formula_prefix',
                    $field,
                    (string)__('CSV and TSV prefix this value with an apostrophe for spreadsheet safety. XML and JSON preserve it.')
                );
            }
        }

        if (($preset['purpose'] ?? '') === 'listing') {
            if (isset($valid['quantity'], $valid['availability'])
                && ((int)$valid['quantity'] < 1 || $valid['availability'] !== 'in_stock')) {
                $findings[] = $this->finding('error', 'listing_stock_unavailable', 'quantity',
                    (string)__('A new listing requires a salable SKU with a positive allocation.'));
            }
            if (isset($valid['image_link']) && !str_starts_with($valid['image_link'], 'https://')) {
                $findings[] = $this->finding('error', 'listing_image_insecure', 'image_link',
                    (string)__('Use a public HTTPS product image for the listing.'));
            }
        }
        if ($preset['support'] === 'api' && isset($valid['availability'], $valid['quantity'])
            && $valid['availability'] === 'out_of_stock' && (int)$valid['quantity'] > 0
        ) {
            $findings[] = $this->finding('error', 'conflicting_marketplace_quantity', 'quantity',
                (string)__('Set quantity to zero for an unavailable offer. Check the mapped inventory source.'));
        }
        if ($preset['support'] === 'api' && isset($valid['marketplace_id'])
            && !preg_match('/^[1-9][0-9]{0,39}$/D', $valid['marketplace_id'])
        ) {
            $findings[] = $this->finding('error', 'invalid_offer_reference', 'marketplace_id',
                (string)__('Map the numeric offer or unit identifier assigned by the connected marketplace.'));
        }
        $identifierColumns = array_intersect(['brand', 'gtin', 'mpn'], array_keys($fields));
        if (in_array($preset['family'], ['google', 'microsoft'], true) && ($identifierColumns !== [] || isset($fields['identifier_exists']))) {
            $condition = $row['condition'] ?? '';
            if (is_string($condition) && Fields::isBlank($condition)) {
                $findings[] = $this->finding(
                    'warning',
                    'missing_google_condition',
                    'condition',
                    (string)__('Confirm the product is new or provide its actual condition.')
                );
            }

            $declaredMissing = in_array($valid['identifier_exists'] ?? '', ['no', 'false'], true);
            $hasIdentifier = isset($valid['gtin']) || isset($valid['brand'], $valid['mpn']);
            if (!empty($preset['rules']['identity']) && !$hasIdentifier) {
                $findings[] = $this->finding('error', 'missing_destination_identifier', 'gtin',
                    (string)__('This destination needs a valid GTIN or a brand and manufacturer part number.'));
            } elseif ($declaredMissing && ($hasIdentifier || (is_string($row['gtin'] ?? null) && !Fields::isBlank($row['gtin'])))) {
                $findings[] = $this->finding(
                    'error',
                    'conflicting_identifier_exists',
                    'identifier_exists',
                    (string)__('Review the identifier policy. This item has a GTIN or a brand and MPN.')
                );
            } elseif (!$hasIdentifier && !$declaredMissing) {
                $findings[] = $this->finding(
                    ($channel === 'cj_direct' || in_array($valid['identifier_exists'] ?? '', ['yes', 'true'], true)) ? 'error' : 'warning',
                    'missing_google_identifiers',
                    'gtin',
                    (string)__('Provide a manufacturer-assigned GTIN when available, or provide the brand and MPN.')
                );
            }
        } elseif (in_array($channel, ['snapchat', 'x_shopping'], true)) {
            if (!isset($valid['brand']) && !isset($valid['gtin']) && !isset($valid['mpn'])) {
                $findings[] = $this->finding('error', 'missing_catalog_identifier', 'brand',
                    (string)__('Provide a valid brand, GTIN or manufacturer part number for this catalog.'));
            }
        } elseif ($preset['family'] === 'meta' && $identifierColumns !== []) {
            if (!isset($valid['brand']) && !isset($valid['gtin']) && !isset($valid['mpn'])) {
                $findings[] = $this->finding(
                    'error',
                    'missing_meta_identifier',
                    'brand',
                    (string)__('Provide a valid brand, GTIN, or manufacturer part number for Meta.')
                );
            } elseif (!isset($valid['brand'])) {
                $findings[] = $this->finding(
                    'warning',
                    'missing_meta_brand',
                    'brand',
                    (string)__('Provide the brand when available, particularly for Meta Shops.')
                );
            }

            if (isset($valid['title']) && mb_strlen($valid['title'], 'UTF-8') > 65) {
                $findings[] = $this->finding(
                    'warning',
                    'meta_title_may_truncate',
                    'title',
                    (string)__('Meta recommends titles of 65 characters or fewer to avoid truncation.')
                );
            }

            if (isset($valid['description'], $valid['title']) && $valid['description'] === $valid['title']) {
                $findings[] = $this->finding(
                    'warning',
                    'meta_description_repeats_title',
                    'description',
                    (string)__('Describe the product in more detail than the title provides.')
                );
            }
        }

        if ($channel === 'glami') {
            if (($row['availability'] ?? '') !== 'in_stock' || ($row['lead_time'] ?? '') !== '0') {
                $findings[] = $this->finding('error', 'glami_stock', 'lead_time',
                    (string)__('Filter to available sizes and map their delivery date to zero.'));
            }
            if (isset($valid['id']) && !preg_match('~\A[\p{L}\p{N}/\\\\_.: -]+\z~u', $valid['id'])) {
                $findings[] = $this->finding('error', 'glami_id', 'id',
                    (string)__('Choose an ID with letters, digits, spaces, dots, slashes, hyphens, underscores or colons.'));
            }
        }

        if ($preset['family'] === 'ceneo' && !isset($valid['brand']) && !isset($valid['gtin'])
            && !isset($valid['mpn']) && !isset($valid['isbn'])
        ) {
            $findings[] = $this->finding('error', 'missing_ceneo_attributes', 'brand',
                (string)__('Map at least one product attribute such as the brand, EAN, MPN or ISBN for Ceneo.'));
        }
        if ($channel === 'chatgpt' && isset($valid['item_group_id']) && $valid['item_group_id'] === ($valid['id'] ?? '')) {
            $findings[] = $this->finding('error', 'reused_group_id', 'item_group_id',
                (string)__('Use a different group ID for the parent listing.'));
        }

        if (isset($valid['item_group_id']) && array_intersect(['color', 'size', 'material', 'pattern', 'gender', 'age_group'], array_keys($fields)) !== []
            && !Fields::hasVariantOptions($valid) && !isset($valid['variant_names'], $valid['variant_values'])
        ) {
            $findings[] = $this->finding(
                $channel === 'chatgpt' ? 'error' : 'warning',
                'missing_variant_attributes',
                'item_group_id',
                (string)__('Provide the attributes that distinguish this variant, such as color or size.')
            );
        }

        if ((in_array($preset['base'] ?? $channel, ['google', 'google_apparel', 'google_unit_pricing', 'google_certification'], true)
                || in_array($preset['schema'] ?? '', ['google_xml', 'google_tsv'], true))
            && in_array($valid['availability'] ?? '', ['preorder', 'backorder'], true) && !isset($valid['availability_date'])
        ) {
            $findings[] = $this->finding('error', 'missing_availability_date', 'availability_date',
                (string)__('Provide the availability date for a preorder or backorder.'));
        }
        if (in_array($channel, ['pricemania', 'compari_ro'], true)) {
            if (!in_array($row['availability'] ?? '', ['in_stock', 'out_of_stock'], true)) {
                $findings[] = $this->finding('error', 'unknown_delivery_stock', 'availability',
                    (string)__('Confirm the stock status before deriving delivery information.'));
            } elseif ($channel === 'pricemania' && $row['availability'] === 'in_stock' && (int)($valid['lead_time'] ?? 0) === 100) {
                $findings[] = $this->finding('error', 'conflicting_delivery_stock', 'lead_time',
                    (string)__('Code 100 is reserved for unavailable products.'));
            }
        }
        if ($channel === 'applovin' && isset($valid['sale_price']) && !isset($valid['sale_price_effective_date'])) {
            $findings[] = $this->finding('error', 'missing_sale_dates', 'sale_price_effective_date',
                (string)__('Map the promotional price period so the sale is active during the intended dates.'));
        }
        if (isset($valid['sale_price_effective_date']) && !isset($valid['sale_price'])) {
            $findings[] = $this->finding('error', 'sale_dates_without_price', 'sale_price_effective_date',
                (string)__('Provide a valid sale price before adding its effective dates.'));
        }
        if (isset($valid['unit_pricing_measure']) !== isset($valid['unit_pricing_base_measure'])) {
            $findings[] = $this->finding('warning', 'incomplete_unit_pricing', 'unit_pricing_base_measure',
                (string)__('Provide both the product measure and the unit pricing base measure.'));
        } elseif (isset($valid['unit_pricing_measure'], $valid['unit_pricing_base_measure'])
            && Fields::measureType($valid['unit_pricing_measure'], 'unit_pricing_measure')
                !== Fields::measureType($valid['unit_pricing_base_measure'], 'unit_pricing_base_measure')
        ) {
            $findings[] = $this->finding('error', 'unit_measure_mismatch', 'unit_pricing_base_measure',
                (string)__('Use the same type of units for the product measure and its pricing base.'));
        }
        if ($channel === 'google_regional_inventory' && !isset($valid['price']) && !isset($valid['availability'])) {
            $findings[] = $this->finding('error', 'empty_region_override', 'availability',
                (string)__('Provide at least one regional price or availability override.'));
        }
        if ($channel === 'google_local_inventory' && isset($valid['quantity'], $valid['availability'])
            && (($valid['availability'] === 'out_of_stock' && (int)$valid['quantity'] > 0)
                || (in_array($valid['availability'], ['in_stock', 'limited_availability'], true) && (int)$valid['quantity'] === 0))
        ) {
            $findings[] = $this->finding('error', 'local_stock_mismatch', 'quantity',
                (string)__('Use a quantity that matches the availability at this location.'));
        }
        if (($preset['base'] ?? $channel) === 'pinterest' && isset($valid['variant_names']) !== isset($valid['variant_values'])) {
            $findings[] = $this->finding('warning', 'incomplete_variant_values', 'variant_values',
                (string)__('Provide both variant names and their corresponding values.'));
        }

        foreach (['shipping', 'product'] as $kind) {
            $units = [];
            foreach (['length', 'width', 'height'] as $axis) {
                $field = $kind . '_' . $axis;
                if (isset($valid[$field])) {
                    $units[] = substr($valid[$field], -2);
                }
            }
            if (count(array_unique($units)) > 1 || ($kind === 'shipping' && $units && count($units) !== 3)) {
                $findings[] = $this->finding('error', 'dimension_set', $kind . '_length',
                    (string)__('Use one unit for the dimensions and include all three shipping measurements.'));
            }
        }
        if (isset($valid['min_handling_time'], $valid['max_handling_time'])
            && (int)$valid['min_handling_time'] > (int)$valid['max_handling_time']) {
            $findings[] = $this->finding('error', 'handling_order', 'max_handling_time',
                (string)__('Maximum handling days cannot be below the minimum.'));
        }
        if (isset($preset['base'])) {
            $purpose = $preset['purpose'];
            $expected = match ($purpose) {
                'resale' => ['condition', ['used']],
                'refurbished' => ['condition', ['refurbished']],
                'early' => ['availability', ['preorder']],
                'backorder' => ['availability', ['backorder']],
                'kit' => ['is_bundle', ['yes', 'true']],
                default => null,
            };
            if ($expected && isset($valid[$expected[0]]) && !in_array($valid[$expected[0]], $expected[1], true)) {
                $findings[] = $this->finding('error', 'wrong_program_value', $expected[0],
                    (string)__('This template expects %1 for %2.', $expected[1][0], $expected[0]));
            }
            if ($purpose === 'books' && isset($valid['gtin']) && !preg_match('/^97[89]\d{10}$/D', $valid['gtin'])) {
                $findings[] = $this->finding('error', 'edition_gtin', 'gtin', (string)__('Use the ISBN-13 for this edition.'));
            }
            if ($purpose === 'grouped' && (!Fields::hasVariantOptions($valid)
                || ($valid['id'] ?? '') === ($valid['item_group_id'] ?? ''))) {
                $findings[] = $this->finding('error', 'invalid_selection', 'item_group_id',
                    (string)__('Choose a distinct parent and map at least one selected option.'));
            }
        }
        if ((isset($preset['base']) || $channel === 'google_patch_images') && isset($valid['additional_image_link'])) {
            $images = array_map('trim', explode(',', $valid['additional_image_link']));
            if (count($images) !== count(array_unique($images)) || in_array($valid['image_link'] ?? '', $images, true)) {
                $findings[] = $this->finding('error', 'repeated_image', 'additional_image_link',
                    (string)__('Provide distinct extra images and exclude the main photo.'));
            }
        }
        if (($preset['purpose'] ?? '') === 'pins' && isset($valid['variant_names'], $valid['variant_values'])
            && count(explode(',', $valid['variant_names'])) !== count(explode(',', $valid['variant_values']))) {
            $findings[] = $this->finding('error', 'option_count', 'variant_values',
                (string)__('Match each variant option name with one selected value.'));
        }
        return $findings;
    }

    private function finding(string $severity, string $code, string $field, string $message): array
    {
        return ['severity' => $severity, 'code' => $code, 'field' => $field, 'message' => $message];
    }

    private function message(string $code, string $field, string $channel): string
    {
        return (string)match ($code) {
            'missing_required_field' => $field === 'availability'
                ? __('Determine whether the product is in stock or out of stock.')
                : __('Provide the required value for %1.', $field),
            'invalid_field_type' => __('Provide %1 as text.', $field),
            'invalid_text_encoding' => __('Use valid UTF-8 without unsupported control characters for %1.', $field),
            'field_too_long' => __('Limit %1 to %2 characters.', $field, Fields::characterLimit($field, $channel)),
            'invalid_catalog_cell' => __('Remove commas, line breaks and spreadsheet formula prefixes from %1.', $field),
            'invalid_catalog_id' => __('Use only letters A-Z, numbers, underscores and hyphens for the product ID.'),
            'invalid_catalog_image' => $channel === 'applovin'
                ? __('Use a JPEG or PNG image URL.') : __('Use a JPEG, PNG or WebP image URL.'),
            'destination_condition' => __('Only products with condition %1 are accepted here.', Presets::get($channel)['rules']['condition']),
            'invalid_identifier' => __('Remove leading or trailing whitespace and control characters from %1.', $field),
            'invalid_gtin_format' => __('Enter an 8-, 12-, 13-, or 14-digit GTIN without separators.'),
            'invalid_gtin_checksum' => __('The GTIN check digit is incorrect. Check the manufacturer’s barcode.'),
            'restricted_gtin_prefix' => __('Provide a GTIN outside Google’s restricted and coupon prefix ranges.'),
            'invalid_url' => Fields::requiresHttps($field, $channel)
                ? __('Provide an absolute HTTPS URL for %1. Verify the secure base URL and media settings for this store view.', $field)
                : __('Provide a valid, absolute HTTP or HTTPS URL for %1.', $field),
            'invalid_target_countries' => (string)__('Map unique destination codes from US, CA and MX, separated by commas.'),
            'invalid_availability' => isset(Presets::get($channel)['rules']['stock'])
                ? __('Only in-stock products are accepted here.') : __('Use a supported availability value for the selected channel.'),
            'invalid_isbn' => __('Enter a valid 10- or 13-character ISBN without separators.'),
            'invalid_image_list' => __('Provide up to 10 valid image URLs separated by commas.'),
            'unexpected_currency' => __('Use %1 for this preset.', Presets::get($channel)['currency']),
            'invalid_boolean' => __('Use yes or no, or true or false, for %1.'),
            'invalid_integer' => __('Use a nonnegative whole number for %1 and a number of at least two for a multipack.'),
            'invalid_vat_rate' => __('Enter a VAT rate between 0 and 100 using a decimal point when needed.'),
            'invalid_marketplace_code' => __('Use a supported marketplace code or quantity for %1.'),
            'invalid_dimension' => __('Use cm or in. Product dimensions range from 1 to 3000. Shipping dimensions range from 1 to 400 cm or 1 to 150 in.'),
            'cost_currency_mismatch' => __('Use the same currency for the cost of goods and the selling price.'),
            'invalid_weight' => __('Use a positive amount followed by g, kg, oz or lb.'),
            'invalid_unit_measure' => __('Use a positive measure followed by a supported unit. Use a whole number for the base measure.'),
            'invalid_energy_class' => __('Enter a supported energy-efficiency class.'),
            'invalid_certification' => __('Enter the certification as authority:name:code, such as EC:EPREL:123456.'),
            'invalid_date' => __('Use a valid ISO 8601 date or date and time.'),
            'invalid_date_range' => __('Use two valid ISO 8601 dates separated by a slash, with the earlier date first.'),
            'invalid_country' => __('Enter the two-letter country code in uppercase.'),
            'invalid_language' => __('Enter a language tag, such as en or nl-BE.'),
            'invalid_pickup_method' => __('Enter a supported pickup method for the store.'),
            'invalid_pickup_sla' => __('Enter a supported pickup service level, such as same_day or next_day.'),
            'invalid_size_system' => __('Enter a supported size system, such as EU or US.'),
            'invalid_size_type' => __('Enter a supported size type, such as regular or petite.'),
            'invalid_condition' => __('Use new, refurbished, or used for condition.'),
            'invalid_price_format' => __('Enter %1 as an amount and currency code, such as 12.34 USD.', $field),
            'invalid_currency' => __('Use a recognized ISO 4217 currency code for %1.', $field),
            'non_positive_price' => __('Enter an amount greater than zero for %1.', $field),
            'sale_price_without_price' => __('Provide a valid regular price before adding a sale price.'),
            'sale_price_currency_mismatch' => __('Use the same currency for the sale price and the regular price.'),
            'sale_price_not_lower' => __('Set the sale price below the regular price.'),
            'invalid_gender' => __('Use female, male, or unisex for gender.'),
            'invalid_age_group' => $channel === 'meta'
                ? __('Use newborn, infant, toddler, kids, teen, adult, or all ages for age group.')
                : __('Use newborn, infant, toddler, kids, or adult for age group.'),
            'invalid_color' => __('Use a color name for color.'),
            'placeholder_brand' => __('Provide the manufacturer’s brand when available.'),
            'invalid_category_id' => __('Use a positive Google product category ID or the complete category path.'),
            default => __('Review the value of %1.', $field),
        };
    }
}
