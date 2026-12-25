<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit;

use KramKit\ProductFeed\Model\Analysis;
use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Offer;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class AnalysisTest extends TestCase
{
    private function profile(array $overrides = []): array
    {
        $attrs = array_fill_keys([
            'name', 'description', 'short_description', 'manufacturer', 'ean', 'color', 'size', 'tone',
        ], '');
        return (new Definition())->validate($overrides + ['name' => 'Sample', 'store_id' => 3], [3 => 'EN'], $attrs);
    }

    private function product(array $changes = []): array
    {
        return $changes + [
            'entity_id' => 1, 'sku' => 'TEST-1', 'type' => 'simple', 'visible' => true,
            'attributes' => ['name' => '青いシャツ', 'description' => 'Organic cotton', 'tone' => '青', 'size' => 'S'],
            'price' => '12.00 EUR', 'sale_price' => '10.00 EUR', 'link' => 'https://example.com/shirt',
            'image_link' => 'https://example.com/blue.jpeg', 'salable' => true, 'category_ids' => [2],
            'parent_sku' => '', 'parent_attributes' => [], 'parent_image_link' => '', 'parent_category_ids' => [],
            'variant_options' => [], 'child_count' => 0, 'issues' => [],
        ];
    }

    private function inspect(iterable $rows, array $settings = [], bool $preview = false): array
    {
        $analysis = new Analysis(new Offer(), new Auditor(), new Definition());
        return $analysis->inspect($rows, $this->profile($settings), static function () {
        }, $preview);
    }

    public function testRepairRechecksIdentifiersDuplicatesAndUnrelatedBlockingIssues(): void
    {
        $options = ['mapping' => ['gtin' => '=400-6381-333931']];
        $p = $this->product();
        self::assertSame(1, $this->inspect([$p], $options)['counts']['rejected']);
        $fixed = $this->inspect([$p, ['entity_id' => 2, 'sku' => 'SECOND'] + $p], ['repair_enabled' => 1] + $options, true);
        self::assertSame(2, $fixed['counts']['repaired_offers']);
        self::assertSame(1, $fixed['counts']['rescued_offers']);
        self::assertSame(1, $fixed['codes']['duplicate_gtin']);
        self::assertSame('4006381333931', $fixed['samples'][0]['row']['gtin']);
        self::assertSame('12.00 EUR', $fixed['samples'][0]['row']['price']);
        $wrong = $this->inspect([$p], ['repair_enabled' => 1, 'mapping' => ['gtin' => '=400-6381-333930']]);
        self::assertSame(1, $wrong['counts']['rejected']);
        self::assertSame(0, $wrong['counts']['repaired_offers']);
        $unsafe = $this->inspect([['price' => ''] + $p], ['repair_enabled' => 1] + $options);
        self::assertSame(0, $unsafe['counts']['rescued_offers']);
    }

    public function testRepairUsesChildTextAndHonorsTheCharacterLimit(): void
    {
        $item = $this->product(['attributes' => ['name' => str_repeat('É', 210), 'short_description' => 'Shirt']]);
        $result = $this->inspect([$item], ['repair_enabled' => 1, 'mapping' => ['description' => 'description']], true);
        self::assertSame(1, $result['counts']['rescued_offers']);
        self::assertSame('Shirt', $result['samples'][0]['row']['description']);
        self::assertSame(str_repeat('É', 150), $result['samples'][0]['row']['title']);
    }

    public function testRejectsInvalidProfileFieldsAndUnsafeMappings(): void
    {
        foreach (
            [
            ['limit_to_salable' => 1], ['channel' => 'ebay_sync', 'format' => 'csv'],
            ['channel' => 'amazon_sync', 'format' => 'jsonl', 'stock' => 'in_stock'],
            ['channel' => 'amazon_sync', 'format' => 'jsonl', 'attribution_enabled' => 1],
            ['channel' => 'amazon_sync', 'format' => 'jsonl', 'refresh_minutes' => 2],
            ['store_id' => 0], ['store_id' => '3x'], ['store_id' => 4], ['channel' => 'other'], ['format' => 'sql'],
            ['stock' => 'true'], ['interval' => 5], ['min_price' => '-1'], ['min_price' => '5', 'max_price' => 4],
            ['min_percent' => '101'], ['category_ids' => '1,abc'], ['category_map' => "2=Shirts\n2=Pants"],
            ['mapping' => ['gtin' => 'cost']], ['mapping' => ['title' => 'parent.cost']],
            ['mapping' => ['price' => '=1']],
            ['mapping' => ['brand' => '=Text|manufacturer']], ['mapping' => ['title' => '']],
            ['mapping' => ['gtin' => ['ean']]], ['mapping' => ['title' => 'name|']], ['name' => "\0Broken"],
            ['value_map' => 'gtin:1=2'], ['value_map' => "color:Red=Blue\ncolor:Red=Pink"],
            ['unexpected' => 'danger'], ['name' => str_repeat('é', 121)],
            ] as $input
        ) {
            try {
                $this->profile($input);
                self::fail('Invalid input was accepted: ' . json_encode($input));
            } catch (LocalizedException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testParentFallbackCategoryPriorityAndPriceRange(): void
    {
        $variant = $this->product([
            'visible' => false, 'parent_sku' => 'GROUP', 'image_link' => '',
            'parent_image_link' => 'https://example.com/parent.jpg', 'parent_category_ids' => [12],
            'parent_attributes' => ['manufacturer' => 'Étoile', 'ean' => '4006381333931'],
            'variant_options' => ['tone' => '青', 'size' => 'S'],
        ]);
        $d = [
            'category_ids' => '12, 18', 'category_map' => "12=Clothing > Shirts\n2=General",
            'sku_prefix' => 'GRO', 'variants' => 'variants', 'channel' => 'meta',
            'min_price' => '10', 'max_price' => '11',
            'mapping' => ['color' => 'color|tone', 'custom_label_0' => '=Summer'],
        ];
        $sample = $this->inspect([$variant], $d, true)['samples'][0];
        self::assertSame('eligible', $sample['status']);
        self::assertSame('Étoile', $sample['row']['brand']);
        self::assertSame('', $sample['row']['gtin']);
        self::assertSame('GROUP', $sample['row']['item_group_id']);
        self::assertSame('Clothing > Shirts', $sample['row']['google_product_category']);
        self::assertSame('青', $sample['row']['color']);
        self::assertSame('Summer', $sample['row']['custom_label_0']);
        self::assertSame(['parent_image'], array_column($sample['issues'], 'code'));
        self::assertSame(1, $this->inspect([$variant])['codes']['unmapped_variant_axis']);
    }

    public function testOptionReplacementsAreScopedAndDuplicateSelectionsAreRejected(): void
    {
        $variant = $this->product([
            'parent_sku' => 'PARENT', 'variant_options' => ['tone' => '青'], 'salable' => false,
        ]);
        $other = ['sku' => 'TEST-2', 'entity_id' => 2] + $variant;
        $report = $this->inspect([$variant, $other], [
            'mapping' => ['color' => 'tone', 'gender' => '=Men'],
            'value_map' => "color:青=Blue\ngender:Men=male",
        ], true);
        self::assertSame('Blue', $report['samples'][0]['row']['color']);
        self::assertSame('male', $report['samples'][0]['row']['gender']);
        self::assertSame(1, $report['counts']['variants']);
        self::assertSame(1, $report['counts']['out_of_stock']);
        self::assertSame(1, $report['codes']['duplicate_variant']);
        self::assertArrayNotHasKey('unmapped_variant_axis', $report['codes']);
    }

    public function testGateUsesOffersOnlyAndKeepsDiagnostics(): void
    {
        $rows = [
            $this->product(['type' => 'configurable']), $this->product(['type' => 'bundle']),
            $this->product(['salable' => false]), $this->product(['visible' => false]),
            $this->product(['salable' => null]), $this->product(['price' => '', 'sale_price' => '']),
            $this->product(['image_link' => '']), $this->product(),
        ];
        $report = $this->inspect($rows, ['stock' => 'in_stock', 'min_percent' => 26, 'min_price' => 1]);
        self::assertSame(8, $report['counts']['scanned']);
        self::assertSame(1, $report['counts']['parents']);
        self::assertSame(3, $report['counts']['filtered']);
        self::assertSame(3, $report['counts']['rejected']);
        self::assertSame(1, $report['counts']['eligible']);
        self::assertSame(25.0, $report['coverage']);
        self::assertNotEmpty($report['reason']);
        self::assertSame(1, $report['codes']['no_children']);
        self::assertSame('', $this->inspect($rows, ['stock' => 'in_stock', 'min_percent' => 25])['reason']);
        self::assertNotEmpty($this->inspect([])['reason']);
    }

    public function testDuplicateBarcodeDoesNotHideFirstValidProduct(): void
    {
        $product = $this->product();
        $product['attributes']['ean'] = '4006381333931';
        $duplicate = $product;
        $duplicate['attributes']['ean'] = '04006381333931';
        $duplicate['entity_id'] = 3;
        $report = $this->inspect([['image_link' => ''] + $product, $product, $duplicate]);
        self::assertSame(1, $report['counts']['eligible']);
        self::assertSame(2, $report['counts']['rejected']);
        self::assertSame(1, $report['codes']['duplicate_gtin']);
        self::assertSame(3, $report['examples']['duplicate_gtin']['entity_id']);
    }

    public function testPreviewStopsAtFiftyAndBoundsExamples(): void
    {
        $rows = (function () {
            for ($i = 0; $i < 50; ++$i) {
                yield $this->product();
            }
            self::fail('The preview fetched another batch.');
        })();
        $report = $this->inspect($rows, [], true);
        self::assertSame(50, $report['counts']['scanned']);
        self::assertCount(12, $report['samples']);
    }

    public function testReportQuotesFormulaPrefixesAndPreventsPathSelection(): void
    {
        $files = new Artifacts(new DirectoryList(sys_get_temp_dir()));
        $stream = fopen('php://memory', 'w+b');
        $files->csv($stream, ["\t=cmd", ' +123', '@merchant', '000123', 'Café "XL"']);
        rewind($stream);
        self::assertSame(["'\t=cmd", "' +123", "'@merchant", '000123', 'Café "XL"'], fgetcsv($stream, escape: ''));
        fclose($stream);
        $this->expectException(LocalizedException::class);
        $files->path(1, '../env.php');
    }
}
