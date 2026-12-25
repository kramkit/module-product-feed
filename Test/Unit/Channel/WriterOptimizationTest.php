<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use KramKit\ProductFeed\Model\Channel\Writer;
use PHPUnit\Framework\TestCase;

final class WriterOptimizationTest extends TestCase
{
    public function testCustomizedGoogleXmlKeepsExactElementOrderAndEscaping(): void
    {
        $layout = json_encode(['fields' => [
            'description' => 'description', 'price' => 'price', 'id' => 'id', 'image_link' => 'image_link',
            'link' => 'link', 'availability' => 'availability', 'title' => 'title', 'sale_price' => 'sale_price',
            'custom_label_0' => 'custom_label_0',
        ]], JSON_THROW_ON_ERROR);
        $writer = new Writer();
        $stream = fopen('php://memory', 'w+b');
        $writer->open($stream, 'google', 'xml', 'Feed & “Café”', 'https://store.example.test/', $layout);
        $canonical = $writer->write([
            'custom_label_0' => '0', 'title' => 'Café & 東京', 'id' => 'A-1', 'price' => '12.00 EUR',
            'availability' => 'in_stock', 'link' => 'https://store.example.test/?x=1&y=2',
            'sale_price' => '12.00 EUR', 'image_link' => 'https://store.example.test/item.jpg',
            'description' => "A\r\n<&\"' ]]>", 'unknown_field' => 'Ignored',
        ]);
        $writer->close();
        rewind($stream);
        $document = stream_get_contents($stream);
        fclose($stream);

        self::assertSame([
            'id', 'title', 'description', 'link', 'image_link', 'availability', 'price', 'custom_label_0',
        ], array_keys($canonical));
        $expected = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">
  <channel>
    <title>Feed &amp; “Café”</title>
    <link>https://store.example.test/</link>
    <description>Feed &amp; “Café”</description>
    <item>
      <g:description>A&#13;
&lt;&amp;&quot;&apos; ]]&gt;</g:description>
      <g:price>12.00 EUR</g:price>
      <g:id>A-1</g:id>
      <g:image_link>https://store.example.test/item.jpg</g:image_link>
      <g:link>https://store.example.test/?x=1&amp;y=2</g:link>
      <g:availability>in_stock</g:availability>
      <g:title>Café &amp; 東京</g:title>
      <g:custom_label_0>0</g:custom_label_0>
    </item>
  </channel>
</rss>
XML;
        self::assertSame($expected . "\n", $document);
    }

    public function testReusingWriterRefreshesValidationAndOutputRulesForEachChannel(): void
    {
        $writer = new Writer();
        $row = ['id' => str_repeat('A', 51), 'availability' => 'in_stock', 'price' => '12.00 EUR'];
        foreach (['google', 'meta', 'google'] as $channel) {
            $stream = fopen('php://memory', 'w+b');
            $writer->open($stream, $channel, 'xml', 'Feed', 'https://store.example.test/');
            $canonical = $writer->write($row);
            $writer->close();
            rewind($stream);
            $xml = stream_get_contents($stream);
            fclose($stream);

            self::assertSame($channel === 'meta', isset($canonical['id']));
            self::assertSame('in_stock', $canonical['availability']);
            $availability = $channel === 'meta' ? 'in stock' : 'in_stock';
            self::assertStringContainsString('<g:availability>' . $availability . '</g:availability>', $xml);
        }
    }
}
