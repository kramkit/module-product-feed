<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use KramKit\ProductFeed\Model\Channel\Auditor;
use PHPUnit\Framework\TestCase;

final class AuditorTest extends TestCase
{
    public function testAcceptsUnicodeIdentifiersAndValidLeadingZeroGtin(): void
    {
        $row = $this->validRow();
        $row['id'] = str_repeat('茶', 50);
        $row['gtin'] = '012345678905';
        $row['link'] .= '?color=%E8%8C%B6&size=M#variant';
        $row['size'] = 'M';
        $row['item_group_id'] = '茶-42';

        self::assertSame([], (new Auditor())->inspect($row, 'google'));
        self::assertSame([], (new Auditor())->inspect($row, 'meta'));
    }

    public function testReportsInvalidRequiredValuesWithoutDependingOnTheCatalog(): void
    {
        $row = array_replace($this->validRow(), [
            'id' => "bad\tSKU",
            'title' => "bad\xff",
            'description' => "bad\x00",
            'link' => 'https://user:password@example.test/cup',
            'image_link' => 'https://example.test/cup%XZ.jpg',
            'availability' => " \u{00a0}",
            'condition' => 'unknown',
            'price' => '0.00 EUR',
            'gtin' => '012345678906',
        ]);

        $findings = (new Auditor())->inspect($row, 'google');

        self::assertSame([
            'id' => 'invalid_identifier',
            'title' => 'invalid_text_encoding',
            'description' => 'invalid_text_encoding',
            'link' => 'invalid_url',
            'image_link' => 'invalid_url',
            'availability' => 'missing_required_field',
            'condition' => 'invalid_condition',
            'price' => 'non_positive_price',
            'gtin' => 'invalid_gtin_checksum',
        ], array_column(
            array_filter($findings, static fn (array $finding): bool => $finding['severity'] === 'error'),
            'code',
            'field'
        ));
        foreach ($findings as $finding) {
            self::assertNotSame('', $finding['message']);
        }
    }

    public function testChannelLimitsAndRequirementsDiffer(): void
    {
        $row = array_replace($this->validRow(), [
            'id' => str_repeat('é', 51),
            'title' => str_repeat('茶', 151),
            'condition' => '',
            'brand' => '',
            'mpn' => '',
            'item_group_id' => 'parent',
            'age_group' => 'teen',
        ]);

        $auditor = new Auditor();
        self::assertSame([
            'field_too_long',
            'field_too_long',
            'invalid_age_group',
            'missing_google_condition',
            'missing_google_identifiers',
            'missing_variant_attributes',
        ], array_column($auditor->inspect($row, 'google'), 'code'));

        $findings = $auditor->inspect($row, 'meta');
        self::assertSame(
            ['missing_required_field', 'missing_meta_identifier', 'meta_title_may_truncate'],
            array_column($findings, 'code')
        );
        self::assertSame(['error', 'error', 'warning'], array_column($findings, 'severity'));
    }

    public function testMetaAcceptsManufacturerPartNumberAsTheIdentifier(): void
    {
        $row = array_replace($this->validRow(), ['brand' => '', 'mpn' => 'AC-1234']);
        $findings = (new Auditor())->inspect($row, 'meta');

        self::assertSame(['missing_meta_brand'], array_column($findings, 'code'));
        self::assertSame(['warning'], array_column($findings, 'severity'));
    }

    public function testRejectsMalformedCurrencyAndSalePrice(): void
    {
        $auditor = new Auditor();
        $row = $this->validRow();
        $cases = [
            ['12,34 USD', '', 'invalid_price_format'],
            ['12.34 ZZZ', '', 'invalid_currency'],
            ['1 XXX', '', 'invalid_currency'],
            ['12.34 USD', '9.99 EUR', 'sale_price_currency_mismatch'],
            ['12.34 USD', '012.340 USD', 'invalid_price_format'],
            ['12.34 USD', '012.34 USD', 'sale_price_not_lower'],
            ['9007199254740992.10 USD', '9007199254740992.11 USD', 'sale_price_not_lower'],
        ];
        foreach ($cases as [$price, $salePrice, $expected]) {
            $row['price'] = $price;
            $row['sale_price'] = $salePrice;
            self::assertSame([$expected], array_column($auditor->inspect($row, 'google'), 'code'));
        }

        $row['price'] = '9007199254740992.11 USD';
        $row['sale_price'] = '9007199254740992.10 USD';
        self::assertSame([], $auditor->inspect($row, 'google'));
    }

    public function testValidatesGtinLengthsAndGooglePrefixRanges(): void
    {
        $auditor = new Auditor();
        $row = $this->validRow();

        foreach (['96385074', '4006381333931', '10012345000017'] as $gtin) {
            $row['gtin'] = $gtin;
            self::assertSame([], $auditor->inspect($row, 'google'), $gtin);
        }

        foreach (['00000000', '1234-5678', '１２３４５６７８', '1e12'] as $gtin) {
            $row['gtin'] = $gtin;
            self::assertSame(['invalid_gtin_format'], array_column($auditor->inspect($row, 'meta'), 'code'));
        }

        $row['gtin'] = '0200000000004';
        self::assertSame(
            ['restricted_gtin_prefix'],
            array_column($auditor->inspect($row, 'google'), 'code')
        );
        self::assertSame([], $auditor->inspect($row, 'meta'));
    }

    public function testSpreadsheetFormulaWarningIdentifiesTheField(): void
    {
        $row = array_replace($this->validRow(), ['custom_label_0' => ' ＋12']);
        $findings = (new Auditor())->inspect($row, 'google');

        self::assertSame(['csv_formula_prefix'], array_column($findings, 'code'));
        self::assertSame(['custom_label_0'], array_column($findings, 'field'));
    }

    private function validRow(): array
    {
        return [
            'id' => 'CUP-42',
            'title' => 'Café 茶杯',
            'description' => 'Tasse en céramique - コーヒーカップ',
            'link' => 'https://example.test/cup',
            'image_link' => 'https://example.test/cup.jpg',
            'availability' => 'out_of_stock',
            'condition' => 'new',
            'price' => '12.34 USD',
            'brand' => 'Café',
            'mpn' => 'CUP42',
        ];
    }
}
