<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use DOMDocument;
use DOMXPath;
use KramKit\ProductFeed\Model\Channel\Writer;
use PHPUnit\Framework\TestCase;

final class WriterTest extends TestCase
{
    private const FIELDS = [
        'id', 'title', 'description', 'link', 'image_link', 'availability', 'condition',
        'price', 'sale_price', 'brand', 'gtin', 'mpn', 'item_group_id', 'color', 'size',
        'material', 'pattern', 'gender', 'age_group', 'google_product_category', 'product_type',
        'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4',
    ];

    public function testChannelXmlUsesRssNamespaceAndEscapesText(): void
    {
        $title = 'Café & 茶杯';
        $url = 'https://example.test/?a=1&b=2';
        $productTitle = '<item> Thé & "café" 茶杯 📦';
        $description = "Ligne “un”\r\nLigne deux ]]> &amp;";

        foreach (['google' => 'in_stock', 'meta' => 'in stock'] as $channel => $receivedAvailability) {
            $stream = fopen('php://memory', 'w+b');
            self::assertIsResource($stream);
            $writer = new Writer();
            $writer->open($stream, $channel, 'xml', $title, $url);

            $writer->write([
                'id' => 'TEA-1',
                'title' => $productTitle,
                'description' => $description,
                'link' => $url,
                'availability' => 'in_stock',
                'price' => '12.34 EUR',
                'sale_price' => '12.34 EUR',
                'gtin' => '012345678905',
                'custom_label_2' => "bad\x00",
                'illegal<field' => 'ignored',
            ]);
            $writer->write(['id' => 'TEA-2', 'availability' => 'out_of_stock']);
            $writer->close();

            self::assertIsResource($stream);
            rewind($stream);
            $output = stream_get_contents($stream);
            fclose($stream);

            $document = new DOMDocument();
            self::assertTrue($document->loadXML($output, LIBXML_NONET));
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('g', 'http://base.google.com/ns/1.0');

            self::assertSame('2.0', $xpath->evaluate('string(/rss/@version)'));
            self::assertSame($title, $xpath->evaluate('string(/rss/channel/title)'));
            self::assertSame($url, $xpath->evaluate('string(/rss/channel/link)'));
            self::assertSame(2.0, $xpath->evaluate('count(/rss/channel/item)'));
            self::assertSame($productTitle, $xpath->evaluate('string(//item[1]/g:title)'));
            self::assertSame($description, $xpath->evaluate('string(//item[1]/g:description)'));
            self::assertSame($receivedAvailability, $xpath->evaluate('string(//item[1]/g:availability)'));
            self::assertSame(
                $channel === 'google' ? 'out_of_stock' : 'out of stock',
                $xpath->evaluate('string(//item[2]/g:availability)')
            );
            self::assertSame('012345678905', $xpath->evaluate('string(//item[1]/g:gtin)'));
            self::assertSame(0.0, $xpath->evaluate('count(//item/g:custom_label_2 | //item/g:sale_price)'));
            self::assertStringNotContainsString('ignored', $output);
        }
    }

    public function testBothCsvPresetsRoundTripQuotedValuesAndNeutralizeSpreadsheetFormulas(): void
    {
        $description = "Crème, \"citron\"\r\nPolvere \\ “notte”";
        foreach (['google' => 'out_of_stock', 'meta' => 'out of stock'] as $channel => $receivedAvailability) {
            $stream = fopen('php://memory', 'w+b');
            self::assertIsResource($stream);
            $writer = new Writer();
            $writer->open($stream, $channel, 'csv', 'Feed', 'https://example.test/');
            $writer->write([
                'id' => 'CAFÉ-01',
                'title' => " \t=1+1",
                'description' => $description,
                'availability' => 'out_of_stock',
                'gtin' => '012345678905',
                'price' => '20.00 JPY',
                'sale_price' => '10.00 JPY',
                'custom_label_0' => '+Season',
                'custom_label_1' => '＝Season',
                'custom_label_2' => "bad\xFF",
                'custom_label_3' => '0',
                'unrecognized_field' => 'ignored',
            ]);
            $writer->close();

            rewind($stream);
            $headers = fgetcsv($stream, 0, ',', '"', '');
            $data = fgetcsv($stream, 0, ',', '"', '');
            self::assertSame(self::FIELDS, $headers);
            self::assertCount(count(self::FIELDS), $data);
            $row = array_combine($headers, $data);
            self::assertSame('CAFÉ-01', $row['id']);
            self::assertSame("' \t=1+1", $row['title']);
            self::assertSame($description, $row['description']);
            self::assertSame($receivedAvailability, $row['availability']);
            self::assertSame('012345678905', $row['gtin']);
            self::assertSame('10.00 JPY', $row['sale_price']);
            self::assertSame("'+Season", $row['custom_label_0']);
            self::assertSame("'＝Season", $row['custom_label_1']);
            self::assertSame('', $row['custom_label_2']);
            self::assertSame('0', $row['custom_label_3']);
            self::assertFalse(fgetcsv($stream, 0, ',', '"', ''));
            fclose($stream);
        }
    }

    public function testWriterCanBeReusedAfterClosingAnEmptyFeed(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $writer = new Writer();
        $writer->open($stream, 'google', 'xml', "Feed\x00", 'https://example.test/');
        $writer->close();
        $writer->close();

        rewind($stream);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML(stream_get_contents($stream), LIBXML_NONET));
        self::assertSame(0, $document->getElementsByTagName('item')->length);
        fclose($stream);

        $next = fopen('php://memory', 'w+b');
        self::assertIsResource($next);
        $writer->open($next, 'meta', 'csv', 'Feed', 'https://example.test/');
        $writer->close();
        rewind($next);
        self::assertSame(self::FIELDS, fgetcsv($next, 0, ',', '"', ''));
        self::assertFalse(fgetcsv($next, 0, ',', '"', ''));
        fclose($next);
    }
}
