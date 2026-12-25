<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\RetailFiles;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use PHPUnit\Framework\TestCase;

final class RetailFilesTest extends TestCase
{
    public function testEachDestinationVerifiesInEveryDocumentedFileFormat(): void
    {
        foreach (RetailFiles::all() as $channel => $preset) {
            self::assertSame($preset, array_diff_key(Presets::get($channel), ['source' => true, 'kind' => true]), $channel);
            self::assertSame('direct', $preset['support'], $channel);
            self::assertContains($preset['format'], $preset['direct_formats'], $channel);
            foreach ($preset['direct_formats'] as $format) {
                $findings = (new Auditor())->inspect($this->offer(), $channel, '', $format);
                self::assertNotContains('error', array_column($findings, 'severity'), $channel . '/' . $format);
                self::assertNotEmpty($this->write($channel, $format, $this->offer()));
            }
        }
    }

    public function testRetailFilesUseTheReceivingCatalogsColumnNamesAndStockTokens(): void
    {
        $offer = $this->offer();
        foreach ([
            ['snapchat', 'csv', 'id,title,description,link,image_link,availability,price,condition,brand,gtin,mpn,', 'in stock'],
            ['x_shopping', 'csv', 'id,title,description,link,image_link,availability,price,condition,brand,gtin,mpn,', 'in stock'],
            ['reddit', 'csv', 'id,title,link,image_link,price,description,availability,', 'in_stock'],
            ['adroll', 'csv', 'product_id,title,link,image_link,price,', 'in stock'],
            ['moloco', 'csv', 'product_id,product_title,price,image_link,category,discounted_price,', 'in stock'],
        ] as [$channel, $format, $header, $availability]) {
            $payload = $this->write($channel, $format, $offer);
            self::assertStringStartsWith($header, $payload, $channel);
            self::assertStringContainsString('"' . $availability . '"', $payload, $channel);
            self::assertStringContainsString('"30.20 EUR"', $payload, $channel);
        }

        $payload = $this->write('impact_google', 'xml', $offer);
        self::assertStringContainsString('<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">', $payload);
        self::assertStringContainsString('<g:availability>in_stock</g:availability>', $payload);
        self::assertStringContainsString('<g:sale_price>26.50 EUR</g:sale_price>', $payload);
        self::assertStringContainsString('<g:additional_image_link>https://example.test/other.jpg</g:additional_image_link>', $payload);

        $payload = $this->write('klaviyo', 'xml', $offer);
        self::assertStringContainsString("<Products>\n  <Product>", $payload);
        self::assertStringContainsString('<price>26.50</price>', $payload);
        self::assertStringContainsString('<inventory_quantity>3</inventory_quantity>', $payload);
        self::assertStringNotContainsString('xmlns:g', $payload);
        self::assertStringNotContainsString('EUR', $payload);
    }

    public function testChannelRulesAuditRequiredFieldsImagesIdentifiersAndAvailability(): void
    {
        $offer = $this->offer();
        $noBrand = array_diff_key($offer, ['brand' => '']);
        foreach (['snapchat', 'x_shopping'] as $channel) {
            $findings = (new Auditor())->inspect($noBrand, $channel);
            self::assertContains('error', array_column($findings, 'severity'), $channel);
            $findings = (new Auditor())->inspect($noBrand + ['gtin' => '9780471117094'], $channel);
            self::assertNotContains('error', array_column($findings, 'severity'), $channel);
        }

        self::assertSame('missing_required_field', Fields::invalidReason('condition', 'x_shopping', []));
        self::assertSame('missing_required_field', Fields::invalidReason('product_type', 'moloco', []));
        self::assertSame('missing_required_field', Fields::invalidReason('product_type', 'smartsupp', []));
        self::assertNull(Fields::invalidReason('availability', 'reddit', ['availability' => 'backorder']));
        self::assertSame('invalid_availability', Fields::invalidReason('availability', 'x_shopping', ['availability' => 'pending']));
        self::assertSame('invalid_availability', Fields::invalidReason('availability', 'moloco', ['availability' => 'preorder']));
        self::assertSame('field_too_long', Fields::invalidReason('title', 'x_shopping', ['title' => str_repeat('A', 151)]));
        foreach (['klaviyo', 'moloco', 'sanoma'] as $channel) {
            self::assertSame('invalid_url', Fields::invalidReason('image_link', $channel, [
                'image_link' => 'http://example.test/product.jpg',
            ]), $channel);
        }
    }

    private function write(string $channel, string $format, array $row): string
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        try {
            $writer = new Writer();
            $writer->open($stream, $channel, $format, 'Example Catalog', 'https://example.test/');
            $writer->write($row);
            $writer->close();
            $path = stream_get_meta_data($stream)['uri'];
            (new Verifier())->verify($path, $channel, $format, 1);
            $payload = file_get_contents($path);
            self::assertIsString($payload);
            return $payload;
        } finally {
            fclose($stream);
        }
    }

    private function offer(): array
    {
        return [
            'id' => 'MUG-12',
            'title' => 'Café 茶杯',
            'description' => 'A glazed espresso cup, packaged for gifting.',
            'link' => 'https://example.test/product',
            'image_link' => 'https://example.test/product.jpg',
            'additional_image_link' => 'https://example.test/other.jpg,https://example.test/side.jpg',
            'availability' => 'in_stock',
            'condition' => 'new',
            'price' => '30.20 EUR',
            'sale_price' => '26.50 EUR',
            'brand' => 'Example Studio',
            'google_product_category' => '6049',
            'product_type' => 'Kitchen > Cups',
            'quantity' => '3',
        ];
    }
}
