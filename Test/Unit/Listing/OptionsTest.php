<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Listing;

use KramKit\ProductFeed\Model\Listing\Options;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class OptionsTest extends TestCase
{
    public function testOverridesResolveApprovedFactsAndReplaceListsWithoutRetainingOldValues(): void
    {
        $settings = ['listing' => ['aspects' => ['Brand' => ['Base'], 'Size' => ['L', 'XL']]], 'account' => 'a'];
        $data = Options::normalize('{"defaults":{"label":"{{id}} · {{color}}","tax":1.0},'
            . '"categories":{"10":{"aspects":{"Brand":["From category"],"Size":["{{size}}"]}}},'
            . '"skus":{"001":{"aspects":{"Brand":["Final"]},"account":"b"}}}');
        $resolved = Options::resolve($settings, $data, ['id' => '001', 'category_id' => '10', 'color' => 'Azul', 'size' => 'S']);
        self::assertSame('001 · Azul', $resolved['listing']['label']);
        self::assertSame(1.0, $resolved['listing']['tax']);
        self::assertSame(['Brand' => ['Final'], 'Size' => ['S']], $resolved['listing']['aspects']);
        self::assertSame('a', $resolved['account']);
        self::assertSame('From category', Options::resolve($settings, $data, [
            'id' => '1', 'category_id' => '10', 'color' => 'Blue', 'size' => 'S',
        ])['listing']['aspects']['Brand'][0]);
    }

    public function testInvalidGroupsAndSecretFieldsAreRejectedAtSave(): void
    {
        foreach (['{', '[]', '{"bad":{}}', '{"skus":[]}', '{"categories":{"99":"bad"}}',
            '{"defaults":{"inner":[{"client_secret":"bad"}]}}', '{"skus":{"SKU":{"access-Token":"bad"}}}',
            '{"defaults":{"private_key":"bad"}}', '{"defaults":{"note":"bad\u0001"}}'] as $json) {
            try {
                Options::normalize($json);
                self::fail('Accepted an unsafe listing configuration.');
            } catch (LocalizedException $e) {
                self::assertStringNotContainsString('bad', $e->getMessage());
            }
        }
    }

    public function testMissingPlaceholderAndUnsafeSourceValuesBlockCommands(): void
    {
        foreach (['{{size}}', '{{unknown.field}}', '{{title}}'] as $placeholder) {
            try {
                Options::resolve(['listing' => ['name' => $placeholder]], '', ['id' => 'test', 'title' => "Bad\0data"]);
                self::fail('Accepted an invalid placeholder.');
            } catch (Failure $e) {
                self::assertContains($e->reason, ['invalid_listing_value', 'missing_listing_source_field', 'invalid_listing_placeholder']);
            }
        }
    }
}
