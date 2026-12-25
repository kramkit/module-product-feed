<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\PartnerPresets;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\Writer;
use PHPUnit\Framework\TestCase;

final class PartnerPresetsTest extends TestCase
{
    public function testPartnerHandoffsAreRegisteredWithUsableHeaders(): void
    {
        $mapping = [
            'awin' => ['link', 'deep_link'],
            'impact' => ['id', 'CatalogItemId'],
            'tradedoubler' => ['image_link', 'imageURL'],
            'daisycon' => ['lead_time', 'delivery_time'],
            'cj' => ['id', 'sku'],
            'kelkoo' => ['product_type', 'merchant_category'],
            'pricerunner' => ['brand', 'manufacturer'],
            'geizhals' => ['link', 'deeplink'],
            'billiger' => ['product_type', 'shop_cat'],
            'shopmania' => ['id', 'MPC'],
            'priceme' => ['product_type', 'category_name'],
        ];

        self::assertSame(array_keys($mapping), array_keys(PartnerPresets::all()));
        foreach ($mapping as $channel => [$source, $header]) {
            $preset = Presets::get($channel);
            self::assertSame('starter', $preset['support'], $channel);
            self::assertSame([], $preset['direct_formats'], $channel);
            self::assertSame($header, $preset['fields'][$source], $channel);
            $layout = json_encode(['fields' => $preset['fields']], JSON_THROW_ON_ERROR);
            self::assertSame($preset['fields'], Layout::resolve($channel, $preset['format'], $layout)['fields'], $channel);
        }
    }

    public function testAdvertiserHandoffPreservesBothPricesAndUnavailableStatus(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        try {
            $writer = new Writer();
            $writer->open($stream, 'awin', 'csv', 'Example Catalog', 'https://example.test/');
            $writer->write([
                'id' => 'CUP-42',
                'title' => 'Café 茶杯',
                'description' => 'Porcelain, 200 ml',
                'link' => 'https://example.test/cup',
                'image_link' => 'https://example.test/cup.jpg',
                'product_type' => 'Tableware > Cups',
                'price' => '30.20 EUR',
                'sale_price' => '25.00 EUR',
                'availability' => 'out_of_stock',
            ]);
            $writer->close();

            rewind($stream);
            $headers = fgetcsv($stream, 0, ',', '"', '');
            $values = fgetcsv($stream, 0, ',', '"', '');
            self::assertIsArray($headers);
            self::assertIsArray($values);
            $record = array_combine($headers, $values);
            self::assertSame('CUP-42', $record['product_id']);
            self::assertSame('Café 茶杯', $record['product_name']);
            self::assertSame('Tableware > Cups', $record['merchant_category']);
            self::assertSame('30.20 EUR', $record['price']);
            self::assertSame('25.00 EUR', $record['sale_price']);
            self::assertSame('out_of_stock', $record['availability']);
        } finally {
            fclose($stream);
        }
    }

    public function testMarketSpecificPriceHandoffsCheckCurrency(): void
    {
        foreach (['geizhals' => 'EUR', 'billiger' => 'EUR', 'priceme' => 'NZD'] as $channel => $currency) {
            self::assertNull(Fields::invalidReason('price', $channel, ['price' => '30.20 ' . $currency]), $channel);
            self::assertSame(
                'unexpected_currency',
                Fields::invalidReason('price', $channel, ['price' => '30.20 USD']),
                $channel
            );
        }
    }
}
