<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use DOMDocument;
use DOMXPath;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\MarketFiles;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use PHPUnit\Framework\TestCase;

final class MarketFilesTest extends TestCase
{
    public function testRegisteredPresetsExposeTheDeclaredDirectFormats(): void
    {
        $direct = [
            'compari_ro' => ['xml'],
            'pricemania' => ['xml'],
            'nabava' => ['xml'],
            'prisjakt' => ['csv', 'xml'],
            'zbozi' => ['xml'],
            'favi' => ['xml'],
            'glami' => ['xml'],
            'guenstiger' => ['csv', 'tsv'],
        ];

        foreach (MarketFiles::all() as $key => $preset) {
            self::assertSame($preset, array_diff_key(Presets::get($key), ['source' => true, 'kind' => true]), $key);
            self::assertSame($direct[$key] ?? [], $preset['direct_formats'], $key);
            self::assertSame(isset($direct[$key]) ? 'direct' : 'starter', $preset['support'], $key);
            self::assertSame($preset['fields'], Layout::resolve($key, $preset['format'], '')['fields'], $key);
        }
    }

    public function testPrisjaktCsvPreservesCurrencyAndStockVocabulary(): void
    {
        $row = $this->offer('SEK') + ['availability' => 'out_of_stock'];
        $output = $this->serialize('prisjakt', 'csv', $row);
        self::assertStringStartsWith('id,title,price,link,availability,condition,', $output);
        self::assertStringContainsString('"30.00 SEK","https://example.test/cup","out_of_stock","new"', $output);
    }

    public function testZboziXmlUsesItsNamespaceAndCurrentGrossAmount(): void
    {
        $output = $this->serialize('zbozi', 'xml', $this->offer('CZK'));
        $xml = new DOMDocument();
        self::assertTrue($xml->loadXML($output, LIBXML_NONET));
        $query = new DOMXPath($xml);
        $query->registerNamespace('z', 'http://www.zbozi.cz/ns/offer/1.0');
        self::assertSame('Café 茶杯', $query->evaluate('string(/z:SHOP/z:SHOPITEM/z:PRODUCTNAME)'));
        self::assertSame('24.50', $query->evaluate('string(/z:SHOP/z:SHOPITEM/z:PRICE_VAT)'));
        self::assertSame('0', $query->evaluate('string(/z:SHOP/z:SHOPITEM/z:DELIVERY_DATE)'));
        self::assertSame(2.0, $query->evaluate('count(/z:SHOP/z:SHOPITEM/z:IMGURL_ALTERNATIVE)'));
    }

    public function testFaviXmlUsesRssContentElementsAndOfferValues(): void
    {
        $row = $this->offer('EUR') + ['availability' => 'in_stock'];
        $output = $this->serialize('favi', 'xml', $row);
        $xml = new DOMDocument();
        self::assertTrue($xml->loadXML($output, LIBXML_NONET));
        $query = new DOMXPath($xml);
        $query->registerNamespace('g', Layout::GOOGLE_NAMESPACE);
        self::assertSame('Café 茶杯', $query->evaluate('string(/rss/channel/item/title)'));
        self::assertSame('https://example.test/cup', $query->evaluate('string(/rss/channel/item/link)'));
        self::assertSame('in stock', $query->evaluate('string(/rss/channel/item/g:availability)'));
        self::assertSame('30.00', $query->evaluate('string(/rss/channel/item/g:price)'));
        self::assertSame('24.50', $query->evaluate('string(/rss/channel/item/g:sale_price)'));
    }

    public function testGlamiOptionsAndCurrentGrossPrice(): void
    {
        $row = ['brand' => 'Studio', 'size' => '41', 'size_system' => 'EU', 'color' => 'Blue'] + $this->offer('EUR');
        $output = $this->serialize('glami', 'xml', $row);
        $xml = new DOMDocument();
        self::assertTrue($xml->loadXML($output, LIBXML_NONET));
        $query = new DOMXPath($xml);
        self::assertSame('24.50', $query->evaluate('string(/SHOP/SHOPITEM/PRICE_VAT)'));
        self::assertSame('41', $query->evaluate('string(/SHOP/SHOPITEM/PARAM[PARAM_NAME="size"]/VAL)'));
        self::assertSame('Blue', $query->evaluate('string(/SHOP/SHOPITEM/PARAM[PARAM_NAME="colour"]/VAL)'));
        $stream = tmpfile();
        try {
            fwrite($stream, str_replace('>size<', '>colour<', $output));
            fflush($stream);
            $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
            (new Verifier())->verify(stream_get_meta_data($stream)['uri'], 'glami', 'xml', 1);
        } finally {
            fclose($stream);
        }
    }

    public function testGuenstigerCsvUsesEffectivePriceAndNumericShipping(): void
    {
        $output = $this->serialize('guenstiger', 'csv', $this->offer('EUR'));
        self::assertStringStartsWith('order_number,product_name,manufacturer,ean,mpn,description,price,', $output);
        self::assertStringContainsString('"24.50","https://example.test/cup"', $output);
        self::assertStringContainsString('"0.00"', $output);
    }

    public function testWalmartHandoffPreservesExplicitZeroAndTheShipNode(): void
    {
        $output = $this->serialize('walmart', 'jsonl', ['id' => 'CUP-42', 'warehouse_id' => 'node-a', 'quantity' => '0']);
        self::assertSame(
            ['sku' => 'CUP-42', 'shipNode' => 'node-a', 'amount' => '0'],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    private function serialize(string $channel, string $format, array $row): string
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        try {
            $writer = new Writer();
            $writer->open($stream, $channel, $format, 'Example Catalog', 'https://example.test/');
            $writer->write($row);
            $writer->close();
            (new Verifier())->verify(stream_get_meta_data($stream)['uri'], $channel, $format, 1);
            rewind($stream);
            $output = stream_get_contents($stream);
            self::assertIsString($output);

            return $output;
        } finally {
            fclose($stream);
        }
    }

    private function offer(string $currency): array
    {
        return [
            'id' => 'CUP-42',
            'title' => 'Café 茶杯',
            'description' => 'Porcelain, 200 ml',
            'condition' => 'new',
            'link' => 'https://example.test/cup',
            'image_link' => 'https://example.test/cup.jpg',
            'additional_image_link' => 'https://example.test/cup2.jpg,https://example.test/cup3.jpg',
            'product_type' => 'Tableware > Cups',
            'price' => "30.00 $currency",
            'sale_price' => "24.50 $currency",
            'shipping_cost' => "0.00 $currency",
            'lead_time' => '0',
        ];
    }
}
