<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Library;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Payload;
use PHPUnit\Framework\TestCase;

final class LibraryTest extends TestCase
{
    private const OFFER = [
        'id' => 'A-1', 'title' => 'Pearl', 'description' => 'Handmade porcelain',
        'price' => '12.00 EUR', 'link' => 'https://example.org/a', 'image_link' => 'https://example.org/1.jpg',
        'availability' => 'in_stock', 'condition' => 'new', 'brand' => 'Pearl', 'product_type' => 'Tableware',
        'item_group_id' => 'A', 'color' => 'Blue', 'size' => 'S', 'gender' => 'unisex', 'age_group' => 'adult',
    ];

    public function testCatalogDistinguishesDestinationsAndAssortments(): void
    {
        $c = Library::catalog();
        self::assertSame(count(Presets::all()), $c['count']);
        self::assertGreaterThan(130, $c['direct_destinations']);
        self::assertSame($c['direct_destinations'], array_sum($c['direct_by_kind']));
        self::assertGreaterThan($c['direct_destinations'], $c['destinations']);
        self::assertSame('impact', $c['templates']['impact_google']['destination']);
        self::assertNull($c['templates']['custom']['destination']);
        self::assertSame(['direct' => $c['count'] - 59, 'starter' => 45, 'custom' => 4, 'api' => 10], $c['by_support']);
        self::assertSame($c['direct_destinations'] + 9, $c['by_scope']['channel']);
        self::assertSame(24, $c['by_scope']['supplemental']);
        self::assertSame(95, $c['by_scope']['collection']);
        $contracts = [];
        foreach ($c['templates'] as $key => $info) {
            if ($info['scope'] !== 'collection') {
                continue;
            }
            $base = Presets::get($key)['base'];
            $signature = json_encode([$base, $info['columns'], $info['required']], JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey($signature, $contracts, $key);
            $contracts[$signature] = $key;
        }
    }

    public function testComparisonIncludesRejectedOffersAndReportsPerFieldCounts(): void
    {
        $result = Library::compare([
            ['status' => 'eligible', 'row' => self::OFFER, 'website_stock' => true],
            ['status' => 'rejected', 'row' => ['id' => 'A-2', 'gender' => ''] + self::OFFER],
            ['status' => 'filtered', 'row' => self::OFFER],
            ['status' => 'parent', 'row' => []],
        ], true);
        $t = $result['templates'];
        self::assertSame(2, $result['offers']);
        self::assertSame(1, $t['google_footwear']['passing']);
        self::assertSame(1, $t['google_footwear']['gaps']['gender']['count']);
        self::assertTrue($t['google_footwear']['confirm_condition']);
        self::assertSame(2, $t['google_patch_inventory']['passing']);
        self::assertFalse($t['google_patch_inventory']['confirm_condition']);
        self::assertSame(2, $t['google_patch_barcodes']['gaps']['gtin']['count']);
        self::assertSame(1, $t['google_local_inventory']['gaps']['availability']['count']);
        self::assertSame(0, Library::compare([], true)['offers']);
    }

    public function testDuplicateAndInconsistentSelections(): void
    {
        $items = [];
        foreach ([[], ['id' => 'A-2'], ['id' => 'A-3', 'size' => 'M'], ['id' => 'A-4', 'size' => '']] as $row) {
            $items[] = ['status' => 'eligible', 'row' => $row + self::OFFER];
        }
        $t = Library::compare($items, false)['templates'];
        self::assertSame(2, $t['google_grouped']['passing']);
        self::assertSame(2, $t['google_grouped']['gaps']['item_group_id']['count']);
        $items[0]['row']['gtin'] = $items[1]['row']['gtin'] = '9780471117094';
        $t = Library::compare(array_slice($items, 0, 2), false)['templates'];
        self::assertSame(1, $t['google_books']['passing']);
        self::assertSame(2, $t['google_patch_inventory']['passing']);
    }

    public function testProgramPoliciesAndBounds(): void
    {
        foreach ([
            ['google_books', ['gtin' => '4006381333931'], 'edition_gtin'],
            ['meta_refurbished', [], 'wrong_program_value'],
            ['tiktok_resale', [], 'wrong_program_value'],
            ['google_early', [], 'wrong_program_value'],
            ['google_kit', ['is_bundle' => 'no'], 'wrong_program_value'],
            ['google_patch_images', ['additional_image_link' => self::OFFER['image_link']], 'repeated_image'],
            ['pinterest_pins', ['variant_names' => 'Size,Color', 'variant_values' => 'S'], 'option_count'],
            ['google_patch_processing', ['min_handling_time' => '3', 'max_handling_time' => '2'], 'handling_order'],
            ['google_patch_cost', ['cost_of_goods_sold' => '12.00 USD'], 'cost_currency_mismatch'],
            ['google_patch_parcel', ['shipping_length' => '1 cm', 'shipping_height' => '2 cm', 'shipping_width' => '2 in'], 'dimension_set'],
            ['google_parcel', ['shipping_width' => '151 in'], 'invalid_dimension'],
            ['google_dimensions', ['product_height' => '3001 cm'], 'invalid_dimension'],
            ['google_dimensions', ['product_weight' => '2001 kg'], 'invalid_weight'],
            ['sanoma', ['link' => 'http://example.org/product'], 'invalid_url'],
            ['glami', ['lead_time' => '0', 'availability' => 'out_of_stock'], 'glami_stock'],
            ['glami', ['lead_time' => '0', 'id' => 'A!'], 'glami_id'],
        ] as [$template, $changes, $code]) {
            $issues = (new Auditor())->inspect($changes + self::OFFER, $template);
            self::assertContains($code, array_column(array_filter($issues,
                static fn(array $issue) => $issue['severity'] === 'error'), 'code'), $template);
        }
        self::assertNull(Fields::invalidReason('shipping_length', 'google_parcel', ['shipping_length' => '400 cm']));
    }

    public function testSalePriceReachesBothFileAndSnapshot(): void
    {
        $stream = tmpfile();
        try {
            $writer = new Writer();
            $writer->open($stream, 'klaviyo', 'xml', 'Test', 'https://example.org/');
            $snapshot = $writer->write(['sale_price' => '9.95 EUR'] + self::OFFER);
            $writer->close();
            rewind($stream);
            self::assertStringContainsString('>9.95<', stream_get_contents($stream));
            self::assertSame('9.95 EUR', $snapshot['price']);
            self::assertArrayNotHasKey('sale_price', $snapshot);
        } finally {
            fclose($stream);
        }
    }

    public function testTypedMerchantFieldsAndMetaIsolation(): void
    {
        $row = [
            'product_width' => '5.5 cm', 'shipping_length' => '10 in', 'shipping_width' => '8 in',
            'shipping_height' => '3 in', 'product_weight' => '345 g', 'min_handling_time' => '0',
            'max_handling_time' => '2', 'return_policy_label' => 'regular', 'cost_of_goods_sold' => '6.90 EUR',
        ] + self::OFFER;
        $payload = new Payload();
        $result = $payload->build('google', $row);
        self::assertSame(['value' => 5.5, 'unit' => 'cm'], $result['productWidth']);
        self::assertSame(['value' => 10.0, 'unit' => 'in'], $result['shippingLength']);
        self::assertSame(['value' => 345.0, 'unit' => 'g'], $result['productWeight']);
        self::assertSame('0', $result['minHandlingTime']);
        self::assertSame('regular', $result['returnPolicyLabel']);
        self::assertSame(['amountMicros' => '6900000', 'currencyCode' => 'EUR'], $result['costOfGoodsSold']);
        $this->expectException(Failure::class);
        $this->expectExceptionMessage('unsupported_offer_field');
        $payload->build('meta', $row);
    }
}
