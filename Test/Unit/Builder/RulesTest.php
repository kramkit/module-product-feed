<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Builder;

use KramKit\ProductFeed\Model\Analysis;
use KramKit\ProductFeed\Model\Builder\Rules;
use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Offer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    private const ATTRIBUTES = ['color' => 'Color', 'shade' => 'Shade', 'units' => 'Units', 'vendor' => 'Vendor'];
    private const MAPPING = ['color' => '', 'title' => 'name', 'custom_label_0' => '', 'custom_label_1' => '', 'shipping_label' => ''];

    public function testEmptyRulesPreserveOffers(): void
    {
        $engine = new Rules();
        $row = ['title' => 'Original'];
        foreach (['', '{}', '{"filter":{"mode":"any","children":[]},"transforms":[]}'] as $stored) {
            self::assertSame('', $engine->normalize($stored, self::ATTRIBUTES, self::MAPPING));
            self::assertTrue($engine->matches($engine->prepare($stored), [], $row));
            self::assertSame($row, $engine->transform($engine->prepare($stored), [], $row));
        }
    }

    public function testMixedGroupsUseStoreValuesAndAmounts(): void
    {
        $condition = $this->group(
            'all',
            $this->condition('product.sku', 'starts_with', 'VAR-'),
            $this->group(
                'any',
                $this->condition('field.color', 'equal', '青'),
                $this->condition('parent.vendor', 'contains', 'Étoile'),
            ),
            $this->condition('product.effective_price', 'at_most', '12.50'),
        );
        $engine = new Rules();
        $prepared = $this->validated($engine, ['filter' => $condition]);
        $product = ['sku' => 'VAR-1', 'parent_attributes' => ['vendor' => 'Atelier Étoile']];
        $row = ['price' => '18.00 EUR', 'sale_price' => '12.50 EUR', 'color' => '青'];
        self::assertTrue($engine->matches($prepared, $product, $row));
        self::assertTrue($engine->matches($prepared, $product, ['color' => '紺'] + $row));
        self::assertTrue($engine->matches($prepared, ['parent_attributes' => []] + $product, $row));
        self::assertFalse($engine->matches($prepared, ['sku' => 'OTHER'] + $product, $row));
        self::assertFalse($engine->matches($prepared, $product, ['sale_price' => ''] + $row));
        self::assertFalse($engine->matches($prepared, $product, ['sale_price' => '12,50 EUR'] + $row));
        self::assertFalse($engine->matches($prepared, ['parent_attributes' => []] + $product, ['color' => '赤'] + $row));
    }

    public function testTransformationsShareTheSameSourceShapeAndRunInOrder(): void
    {
        $engine = new Rules();
        $filter = $this->group('all', ["left" => $this->source('attribute.units'), 'op' => 'not_empty']);
        $config = ['filter' => $filter, 'transforms' => [
            ['type' => 'trim', 'field' => 'title'],
            ['type' => 'concat', 'field' => 'title', 'parts' => [
                $this->source('field.title'), $this->source('parent.vendor'), $this->source('attribute.shade'),
            ], 'separator' => ' · '],
            ['type' => 'upper', 'field' => 'title'],
            ['type' => 'math', 'field' => 'custom_label_0', 'operator' => 'multiply',
                'left' => $this->source('product.effective_price'), 'right' => $this->source('attribute.units'), 'decimals' => 2],
            ['type' => 'if', 'field' => 'custom_label_1',
                'when' => $this->group('any', $this->condition('field.custom_label_0', 'at_least', '50')),
                'then' => $this->text('Bundle'), 'otherwise' => $this->text('Single')],
            ['type' => 'set', 'field' => 'shipping_label', 'value' => $this->source('field.custom_label_1')],
        ]];
        $stored = $engine->normalize(json_encode($config, JSON_THROW_ON_ERROR), self::ATTRIBUTES, self::MAPPING);
        self::assertSame(['units', 'vendor', 'shade'], $engine->attributes($stored));
        self::assertSame($stored, $engine->normalize($stored, self::ATTRIBUTES, self::MAPPING));
        $rules = $engine->prepare($stored);
        $product = ['parent_attributes' => ['vendor' => 'Étoile'], 'attributes' => ['units' => '3', 'shade' => '青']];
        $row = ['title' => "\u{00A0}Set\u{2002}", 'price' => '20.00 EUR', 'sale_price' => '16.90 EUR'];
        $result = $engine->transform($rules, $product, $row);
        self::assertSame('SET · ÉTOILE · 青', $result['title']);
        self::assertSame('50.70', $result['custom_label_0']);
        self::assertSame('Bundle', $result['custom_label_1']);
        self::assertSame('Bundle', $result['shipping_label']);
        $single = $engine->transform($rules, ['attributes' => ['units' => '1']] + $product, $row);
        self::assertSame('SET · ÉTOILE', $single['title']);
        self::assertSame('Single', $single['custom_label_1']);
        self::assertFalse($engine->matches($rules, ['attributes' => ['units' => "\u{00A0}"]], $row));
    }

    public function testArithmeticAndConditionalFailuresPreserveThePreviousValue(): void
    {
        $engine = new Rules();
        $step = ['type' => 'math', 'field' => 'custom_label_0', 'operator' => 'divide',
            'left' => $this->text('6'), 'right' => $this->source('attribute.units'), 'decimals' => 1];
        $row = ['custom_label_0' => 'Previous'];
        $prepared = $this->validated($engine, ['transforms' => [$step, [
            'type' => 'if', 'field' => 'custom_label_0', 'when' => $this->group('all', $this->condition('product.sku', 'equal', 'X')),
            'then' => $this->text('Override'),
        ]]]);
        foreach (['0', '-0.0000', '', '2kg', '2e2', '2,00'] as $bad) {
            self::assertSame($row, $engine->transform($prepared, ['attributes' => ['units' => $bad]], $row));
        }
        self::assertSame('2.0', $engine->transform($prepared, ['attributes' => ['units' => '3']], $row)['custom_label_0']);
        self::assertSame('Override', $engine->transform($prepared, ['sku' => 'X'], $row)['custom_label_0']);
        foreach (['add' => '9.0', 'subtract' => '3.0', 'multiply' => '18.0', 'divide' => '2.0'] as $operator => $expected) {
            $prepared = $this->validated($engine, ['transforms' => [['operator' => $operator] + $step]]);
            self::assertSame($expected, $engine->transform($prepared, ['attributes' => ['units' => '3']], $row)['custom_label_0']);
        }
    }

    public function testDefinitionFeedsTheSameRulesToPreviewAndAudit(): void
    {
        $definition = new Definition();
        $configuration = $definition->validate([
            'name' => 'Color feed', 'store_id' => 3, 'channel' => 'meta',
            'mapping' => ['color' => 'shade|color|=Blue', 'brand' => '=Étoile'],
            'category_map' => "44=Apparel > Tops\n25=General",
            'value_map' => 'color:藍=Navy Blue',
            'rules' => json_encode(['filter' => $this->group(
                'all',
                $this->condition('attribute.market', 'equal', 'international'),
                $this->group('any', $this->condition('field.color', 'equal', 'Navy Blue'),
                    $this->condition('product.sku', 'starts_with', 'RETAIL-')),
            ), 'transforms' => [[
                'type' => 'math', 'field' => 'custom_label_0', 'operator' => 'multiply',
                'left' => $this->source('product.effective_price'), 'right' => $this->text('1.25'),
            ]]], JSON_THROW_ON_ERROR),
        ], [3 => 'Store'], self::ATTRIBUTES + array_fill_keys(['name', 'description', 'short_description', 'market'], ''));
        self::assertContains('market', $definition->attributes($configuration));
        $product = [
            'entity_id' => 1, 'sku' => 'VAR-1', 'type' => 'simple', 'visible' => false,
            'attributes' => ['name' => '青いシャツ', 'description' => 'Cotton', 'shade' => '藍', 'market' => 'international'],
            'price' => '12.00 EUR', 'sale_price' => '10.00 EUR', 'link' => 'https://example.com/shirt#shade=8',
            'image_link' => 'https://example.com/picture.jpg', 'salable' => true, 'category_ids' => [25],
            'parent_sku' => 'GROUP', 'parent_attributes' => [], 'parent_image_link' => '', 'parent_category_ids' => [44],
            'variant_options' => ['shade' => '藍'], 'child_count' => 0, 'issues' => [],
        ];
        $filtered = ['entity_id' => 2, 'sku' => 'VAR-2', 'attributes' => ['market' => 'local'] + $product['attributes']] + $product;
        $analysis = new Analysis(new Offer(), new Auditor(), $definition);
        foreach ([true, false] as $preview) {
            $offers = [];
            $summary = $analysis->inspect([$product, $filtered], $configuration, static function ($item) use (&$offers) {
                $offers[] = $item;
            }, $preview);
            self::assertSame(1, $summary['counts']['eligible'], json_encode($summary['codes'], JSON_THROW_ON_ERROR));
            self::assertSame(1, $summary['counts']['filtered']);
            self::assertSame(1, $summary['codes']['rule_filter']);
            self::assertArrayNotHasKey('unmapped_variant_axis', $summary['codes']);
            self::assertSame('Navy Blue', $offers[0]['row']['color']);
            self::assertSame('Apparel > Tops', $offers[0]['row']['google_product_category']);
            self::assertSame('12.50', $offers[0]['row']['custom_label_0']);
        }
    }

    public function testRejectsMalformedUnboundedAndUnsupportedRules(): void
    {
        $engine = new Rules();
        $step = ['type' => 'math', 'field' => 'custom_label_0', 'operator' => 'divide',
            'left' => $this->text('6'), 'right' => $this->text('2')];
        $child = $this->condition('product.sku', 'equal', 'X');
        $nested = $this->group('all', $child);
        for ($depth = 0; $depth < Rules::GROUP_DEPTH; $depth++) {
            $nested = $this->group('all', $nested);
        }
        $bad = [
            '[]', '{', '{"filter":null}', '{"transforms":null}', '{"transform":[]}',
            '{"transforms":[{"type":"call","field":"title","value":"system"}]}',
            str_repeat(' ', Rules::MAX_BYTES + 1),
            ['filter' => $nested],
            ['filter' => $this->group('all', $this->group('any'))],
            ['filter' => $this->group('any', ...array_fill(0, Rules::MAX_CONDITIONS + 1, $child))],
            ['filter' => $this->group('all', $this->condition('attribute.missing', 'equal', 'X'))],
            ['filter' => $this->group('all', $this->condition('product.sku', 'equals', 'X'))],
            ['transforms' => array_fill(0, Rules::MAX_TRANSFORMS + 1, $step)],
            ['transforms' => [['field' => 'title'] + $step]],
            ['transforms' => [['field' => 'price'] + $step]],
            ['transforms' => [['operator' => '**'] + $step]],
            ['transforms' => [['right' => $this->text('0')] + $step]],
            ['transforms' => [['right' => $this->text('2e3')] + $step]],
            ['transforms' => [['decimals' => 7] + $step]],
            ['transforms' => [['type' => 'set', 'field' => 'title', 'value' => $this->text("x\0y")]]],
            ['transforms' => [['type' => 'set', 'field' => 'title', 'value' => $this->text(str_repeat('青', 501))]]],
        ];
        foreach ($bad as $example) {
            $json = is_array($example) ? json_encode($example, JSON_THROW_ON_ERROR) : $example;
            try {
                $engine->normalize($json, self::ATTRIBUTES, self::MAPPING + ['price' => '']);
                self::fail('Accepted unsupported rules: ' . substr($json, 0, 225));
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    private function validated(Rules $engine, array $rules): array
    {
        return $engine->prepare($engine->normalize(json_encode($rules, JSON_THROW_ON_ERROR), self::ATTRIBUTES, self::MAPPING));
    }

    private function condition(string $source, string $operator, string $value): array
    {
        return ['left' => $this->source($source), 'op' => $operator, 'right' => $this->text($value)];
    }

    private function group(string $mode, array ...$children): array
    {
        return compact('mode', 'children');
    }

    private function source(string $ref): array
    {
        return ['kind' => 'source', 'ref' => $ref];
    }

    private function text(string $value): array
    {
        return ['kind' => 'text', 'value' => $value];
    }
}
