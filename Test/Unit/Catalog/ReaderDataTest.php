<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Catalog;

use KramKit\ProductFeed\Model\Catalog\AttributeValues;
use KramKit\ProductFeed\Model\Catalog\Offer;
use KramKit\ProductFeed\Model\Catalog\Relations;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\UrlInterface;
use Magento\MediaStorage\Helper\File\Storage\Database as DatabaseMedia;
use Magento\Store\Model\Store;
use Magento\Tax\Api\Data\QuoteDetailsInterface;
use Magento\Tax\Api\Data\QuoteDetailsInterfaceFactory;
use Magento\Tax\Api\Data\QuoteDetailsItemInterface;
use Magento\Tax\Api\Data\QuoteDetailsItemInterfaceFactory;
use Magento\Tax\Api\Data\TaxClassKeyInterface;
use Magento\Tax\Api\Data\TaxClassKeyInterfaceFactory;
use Magento\Tax\Api\Data\TaxDetailsInterface;
use Magento\Tax\Api\Data\TaxDetailsItemInterface;
use Magento\Tax\Api\TaxCalculationInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\TestCase;

final class ReaderDataTest extends TestCase
{
    public function testDescriptionsBecomePlainInternationalText(): void
    {
        self::assertSame(
            'Café & thé 茶 0',
            AttributeValues::plain(
                '<p>Café&nbsp;&amp; thé</p><div>茶</div><style>.sample{display:none}</style>'
                    . '&lt;script&gt;hidden&lt;/script&gt;{{widget type="Example"}}<br>0'
            )
        );
        self::assertSame('0', AttributeValues::plain(0));
    }

    public function testVariantLinksUseOnlyCompleteValidSelections(): void
    {
        $attributeValues = new AttributeValues($this->createStub(CollectionFactory::class));
        $relations = new Relations(
            $this->createStub(ResourceConnection::class),
            $this->createStub(MetadataPool::class),
            $attributeValues
        );
        $color = $this->createStub(Attribute::class);
        $color->method('getAttributeCode')->willReturn('color');
        $color->method('getFrontendInput')->willReturn('select');
        $color->method('getBackendType')->willReturn('int');
        $color->method('getIsGlobal')->willReturn(1);
        $color->method('getIsVisible')->willReturn(true);
        $color->method('getIsUserDefined')->willReturn(true);
        $size = clone $color;
        $variant = $this->createStub(Product::class);
        $variant->method('getData')->willReturnMap([['color', null, '142']]);
        $labels = ['color' => ['142' => '茶色']];

        self::assertSame(
            [['color' => '茶色'], [5 => 142], []],
            $relations->checkAxes([5], [5 => $color], [5 => true], $variant, [5 => true], $labels)
        );
        [$options, $selection, $issues] = $relations->checkAxes(
            [5, 7],
            [5 => $color, 7 => $size],
            [5 => true],
            $variant,
            [5 => true],
            $labels
        );
        self::assertSame(['color' => '茶色'], $options);
        self::assertSame([], $selection);
        self::assertSame(['configurable_axis_invalid'], array_column($issues, 'code'));

        [, $selection, $issues] = $relations->checkAxes(
            [5],
            [5 => $color],
            [5 => true],
            $variant,
            [5 => true],
            ['color' => ['156' => 'Rød']]
        );
        self::assertSame([], $selection);
        self::assertSame(['variant_option_invalid'], array_column($issues, 'code'));
    }

    public function testTaxedPricesUseTheGuestStoreCalculation(): void
    {
        $taxClass = $this->createStub(TaxClassKeyInterface::class);
        $taxClass->method('setType')->willReturnSelf();
        $taxClass->method('setValue')->willReturnSelf();
        $taxClasses = $this->createStub(TaxClassKeyInterfaceFactory::class);
        $taxClasses->method('create')->willReturn($taxClass);

        $item = $this->createStub(QuoteDetailsItemInterface::class);
        $methods = ['setCode', 'setQuantity', 'setType', 'setTaxClassKey', 'setIsTaxIncluded', 'setUnitPrice'];
        foreach ($methods as $method) {
            $item->method($method)->willReturnSelf();
        }
        $items = $this->createStub(QuoteDetailsItemInterfaceFactory::class);
        $items->method('create')->willReturn($item);
        $quote = $this->createStub(QuoteDetailsInterface::class);
        $quote->method('setItems')->willReturnSelf();
        $quotes = $this->createStub(QuoteDetailsInterfaceFactory::class);
        $quotes->method('create')->willReturn($quote);

        $regular = $this->createStub(TaxDetailsItemInterface::class);
        $regular->method('getPriceInclTax')->willReturn(24.0);
        $sale = $this->createStub(TaxDetailsItemInterface::class);
        $sale->method('getPriceInclTax')->willReturn(18.0);
        $regularTax = $this->createStub(TaxDetailsInterface::class);
        $regularTax->method('getItems')->willReturn(['feed' => $regular]);
        $saleTax = $this->createStub(TaxDetailsInterface::class);
        $saleTax->method('getItems')->willReturn(['feed' => $sale]);
        $tax = $this->createMock(TaxCalculationInterface::class);
        $tax->expects(self::exactly(2))->method('calculateTax')
            ->with($quote, 3, false)->willReturnOnConsecutiveCalls($regularTax, $saleTax);

        $offer = new Offer(
            $tax,
            $this->createStub(TaxConfig::class),
            $taxClasses,
            $quotes,
            $items,
            $this->createStub(Filesystem::class),
            $this->createStub(DeploymentConfig::class),
            $this->createStub(DatabaseMedia::class),
            $this->createStub(MediaConfig::class)
        );
        $product = $this->createStub(Product::class);
        $product->method('getStoreId')->willReturn(3);
        $product->method('getData')->willReturnMap([
            ['feed_regular_price', null, '20.000000'],
            ['feed_final_price', null, '15.000000'],
            ['feed_tax_class_id', null, 2],
        ]);

        self::assertSame(['24.00 EUR', '18.00 EUR'], $offer->prices($product, ['EUR', 1.0, false, true]));
    }

    public function testOffersUseScopedStoreLinksPricesAndMedia(): void
    {
        $mediaConfig = $this->createStub(MediaConfig::class);
        $mediaConfig->method('getBaseMediaPath')->willReturn('catalog/product');
        $mediaConfig->method('getBaseMediaUrlAddition')->willReturn('catalog/product');
        $offer = new Offer(
            $this->createStub(TaxCalculationInterface::class),
            $this->createStub(TaxConfig::class),
            $this->createStub(TaxClassKeyInterfaceFactory::class),
            $this->createStub(QuoteDetailsInterfaceFactory::class),
            $this->createStub(QuoteDetailsItemInterfaceFactory::class),
            $this->createStub(Filesystem::class),
            $this->createStub(DeploymentConfig::class),
            $this->createStub(DatabaseMedia::class),
            $mediaConfig
        );
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturnMap([
            [UrlInterface::URL_TYPE_LINK, true, 'https://example.test/'],
            [UrlInterface::URL_TYPE_MEDIA, true, 'https://cdn.example.test/'],
        ]);
        $store->method('getCode')->willReturn('fr_ca');
        $store->method('isFrontUrlSecure')->willReturn(true);
        $store->method('isUseStoreInUrl')->willReturn(false);
        $product = $this->createStub(Product::class);
        $product->method('getData')->willReturnMap([
            ['image', null, '/t/thé vert.jpg'],
            ['feed_regular_price', null, '10.000000'],
            ['feed_final_price', null, '8.000000'],
        ]);
        $missing = $this->createMock(ReadInterface::class);
        $missing->expects(self::once())->method('isFile')->with('catalog/product/t/thé vert.jpg')->willReturn(false);

        self::assertSame(
            'https://example.test/cup.html?___store=fr_ca#5=142',
            $offer->link($store, 24, 'cup.html', [5 => 142])
        );
        self::assertSame(['13.50 CAD', '10.80 CAD'], $offer->prices($product, ['CAD', 1.35, false, false]));
        self::assertSame(['', ''], $offer->prices($product, ['CAD', 0.0, false, false]));
        self::assertSame('', $offer->image($store, $missing, $product));
        self::assertSame(
            'https://cdn.example.test/catalog/product/t/th%C3%A9%20vert.jpg',
            $offer->image($store, null, $product)
        );
    }
}
