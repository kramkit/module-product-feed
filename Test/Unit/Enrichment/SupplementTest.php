<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Enrichment;

use KramKit\ProductFeed\Model\Enrichment\Suggestions;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class SupplementTest extends TestCase
{
    public function testExactSkuJoinFillsOnlyMissingFieldsAndReportsCoverage(): void
    {
        $data = "\xef\xbb\xbfsku,title,description,color\r\n"
            . "0007,\"Camiseta, azul\",\"Coton \"\"doux\"\"\r\nTissu léger\",青\r\n"
            . "Unused,,,Blue";
        $join = new Supplement(['supplement_data' => $data]);
        $original = ['id' => '0007', 'title' => 'Product', 'description' => '', 'color' => "\u{2002}", 'price' => '1.00 USD'];
        self::assertSame(
            array_replace($original, ['description' => "Coton \"doux\"\r\nTissu léger", 'color' => '青']),
            $join->apply($original)
        );
        self::assertSame(['id' => '7'], $join->apply(['id' => '7']));
        self::assertSame(['id' => 'unused'], $join->apply(['id' => 'unused']));
        self::assertSame(['rows' => 2, 'matched' => 1, 'changed' => 1, 'unused' => 1, 'cells_changed' => 2], $join->summary());
    }

    public function testOverrideHandlesTrailingEmptyTsvField(): void
    {
        $definition = [
            'supplement_data' => "sku\ttitle\tcolor\nA-1\tNew title\t",
            'supplement_format' => 'tsv',
            'supplement_mode' => 'override',
        ];
        self::assertSame($definition + ['supplement_copy_data' => ''], Supplement::normalize($definition));
        $join = new Supplement($definition);
        self::assertSame(
            ['id' => 'A-1', 'title' => 'New title', 'color' => 'Blue'],
            $join->apply(['id' => 'A-1', 'title' => 'Old title', 'color' => 'Blue'])
        );
    }

    public function testMatchedUnchangedSkuCountsAsUsed(): void
    {
        $join = new Supplement(['supplement_data' => "sku,color\nA-1,Blue"]);
        self::assertSame(['id' => 'A-1', 'color' => 'Blue'], $join->apply(['id' => 'A-1', 'color' => 'Blue']));
        self::assertSame(['rows' => 1, 'matched' => 1, 'changed' => 0, 'unused' => 0, 'cells_changed' => 0], $join->summary());
    }

    public function testInvalidSupplementsFailClosed(): void
    {
        $invalid = [
            "sku,title\nA-1,Blue\nA-1,Red",
            "sku,title\nA-1,Blue\nA-1,Blue",
            "sku,title,title\nA-1,Blue,Red",
            "sku,title\nA-1,\"Blue",
            "sku,title\nA-1,\"Blue\"text",
            "sku,title\nA-1,Blu\"e",
            "sku,title,color\nA-1,Blue",
            "sku,title\nA-1,",
            "sku,title\nA-1,\"\tShort text\"",
            "sku,title\nA-1,\"\u{200b}=1+1\"",
            "sku,title\nA-1,\u{ff0b}1",
            "sku,title\r\n=1+1,Blue",
            "sku,title\nA-1,\xff",
            "sku,gtiN\nA-1,123",
            "sku,gtin\nA-1,123",
            "sku,gender\nA-1,Other",
            "sku,title\nA-1," . str_repeat('A', 151),
            str_repeat('A', Supplement::MAX_BYTES + 1),
        ];
        foreach (['id', 'item_group_id', 'price', 'sale_price', 'availability', 'quantity', 'link', 'image_link'] as $field) {
            $invalid[] = "sku," . $field . "\nA-1,value";
        }
        foreach ($invalid as $index => $data) {
            try {
                Supplement::normalize(['supplement_data' => $data]);
                self::fail('Expected invalid supplement case ' . $index . ' to fail.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testSuggestionsUseOnlyPresentFactsAndProduceImportableCsv(): void
    {
        $suggestions = new Suggestions();
        $offer = ['id' => '0009', 'item_group_id' => 'Parent', 'title' => 'T-shirt Étoile', 'brand' => 'Étoile', 'size' => 'M'];
        $catalog = ['color' => 'Bleu marine', 'size' => 'L', 'material' => '=formula', 'gender' => 'UNISEX'];
        $variants = $suggestions->variants($offer, $catalog, 'google');
        self::assertSame(['color' => 'Bleu marine', 'gender' => 'unisex'], $variants);
        $facts = $suggestions->titleFacts($offer + $variants, 'google');
        self::assertSame(['title' => 'T-shirt Étoile', 'color' => 'Bleu marine', 'size' => 'M'], $facts);
        self::assertSame('', $suggestions->title($facts, ['title', 'unknown'], 'google'));
        self::assertSame('', $suggestions->title($facts, ['size'], 'google'));
        $title = $suggestions->title($facts, ['color', 'title', 'size'], 'google');
        $csv = $suggestions->csv([['sku' => '0009', 'title' => $title] + $variants], 'google');
        $result = (new Supplement(['supplement_data' => $csv, 'supplement_mode' => 'override']))->apply($offer);
        self::assertSame('Bleu marine – T-shirt Étoile – M', $result['title']);
        self::assertSame('M', $result['size']);
        self::assertSame('Bleu marine', $result['color']);
        self::assertSame('unisex', $result['gender']);
    }
}
