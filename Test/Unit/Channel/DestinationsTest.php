<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use DOMDocument;
use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\Destinations;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\Library;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Test\Fixture\Offer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class DestinationsTest extends TestCase
{
    public function testPrimaryFilesHaveDistinctDocumentedReceivers(): void
    {
        $index = Library::destinations();
        $catalog = Library::catalog();
        self::assertSame($catalog['direct_destinations'], $index['count']);
        self::assertSame(count($index['destinations']), $index['count']);
        self::assertGreaterThan(130, $index['count']);
        $commerce = ['comparison', 'marketplace', 'shopping', 'advertising', 'affiliate', 'social_commerce'];
        self::assertSame($catalog['commerce_destinations'], array_sum(array_intersect_key($catalog['direct_by_kind'], array_flip($commerce))));
        self::assertGreaterThan(130, $catalog['commerce_destinations']);
        $sources = $labels = $kinds = [];
        $layouts = 0;
        foreach ($index['destinations'] as $id => $service) {
            $primary = $service['layouts'][$service['template']];
            self::assertMatchesRegularExpression('/^[a-z0-9_]+$/D', $id);
            self::assertArrayHasKey($service['kind'], Destinations::kinds());
            self::assertArrayNotHasKey($primary['source'], $sources, $id);
            self::assertArrayNotHasKey($primary['label'], $labels, $id);
            $sources[$primary['source']] = $labels[$primary['label']] = true;
            $kinds[] = $service['kind'];
            foreach ($service['layouts'] as $key => $info) {
                ++$layouts;
                self::assertSame($id, $info['destination']);
                self::assertSame('channel', $info['scope']);
                self::assertSame('direct', $info['support']);
                self::assertSame('https', parse_url($info['source'], PHP_URL_SCHEME));
                self::assertNotFalse(filter_var($info['source'], FILTER_VALIDATE_URL), $key);
                self::assertContains($info['format'], $info['direct_formats'], $key);
                self::assertNotEmpty($info['description']);
                self::assertNotEmpty($info['required']);
                self::assertSame($info, $catalog['templates'][$key]);
            }
        }
        self::assertSame($catalog['by_scope']['channel'], $layouts);
        self::assertEquals($catalog['direct_by_kind'], array_count_values($kinds));
        self::assertSame('kelkoo_direct', Library::destinations('kelkoo')['destinations']['kelkoo']['template']);
        self::assertSame('cj_direct', Library::destinations('cj')['destinations']['cj']['template']);
        self::assertArrayNotHasKey('google_labels', $index['destinations']['google']['layouts']);
        $this->expectException(LocalizedException::class);
        Library::destinations('custom');
    }

    public function testDocumentedStockAndIdentityRestrictions(): void
    {
        self::assertSame('invalid_availability', Fields::invalidReason('availability', 'tradetracker', ['availability' => 'out_of_stock']));
        self::assertSame('invalid_availability', Fields::invalidReason('availability', 'flowbox', ['availability' => 'preorder']));
        self::assertSame('destination_condition', Fields::invalidReason('condition', 'pricuro', ['condition' => 'used']));
        self::assertSame('invalid_url', Fields::invalidReason('link', 'cheapita', ['link' => 'http://example.test/']));
        self::assertSame('invalid_catalog_id', Fields::invalidReason('id', 'easyplatform', ['id' => 'two words']));
        self::assertSame('invalid_catalog_image', Fields::invalidReason('image_link', 'applovin', ['image_link' => 'https://example.test/photo.webp']));
        self::assertSame('invalid_catalog_cell', Fields::invalidReason('title', 'applovin', ['title' => 'Blue, green']));
        self::assertSame('field_too_long', Fields::invalidReason('title', 'easyplatform', ['title' => str_repeat('é', 201)]));
        foreach ([
            ['redprice', ['mpn' => '', 'gtin' => '', 'identifier_exists' => 'no'], 'missing_destination_identifier'],
            ['applovin', ['sale_price_effective_date' => ''], 'missing_sale_dates'],
            ['kelkoo_direct', ['availability' => 'preorder', 'availability_date' => ''], 'missing_availability_date'],
            ['pricemania', ['lead_time' => '100'], 'conflicting_delivery_stock'],
            ['cheapita', ['shipping_cost' => '1.00 USD'], 'unexpected_currency'],
            ['compari_ro', ['price' => '15.00 EUR'], 'unexpected_currency'],
        ] as [$code, $overrides, $error]) {
            $issues = (new Auditor())->inspect($overrides + Offer::forTemplate($code), $code);
            self::assertContains($error, array_column(array_filter($issues, static fn($issue) =>
                $issue['severity'] === 'error'), 'code'), $code);
        }
        $item = ['status' => 'eligible', 'row' => Offer::forTemplate('easyplatform')];
        $second = $item;
        $second['row']['id'] = strtolower($item['row']['id']);
        unset($second['row']['gtin']);
        $result = Library::compare([$item, $second], false)['templates'];
        self::assertSame(1, $result['easyplatform']['gaps']['id']['count']);
        self::assertSame(2, $result['google']['passing']);
    }

    public function testNativePricesAvailabilityAndUtcSaleWindow(): void
    {
        $out = ['availability' => 'out_of_stock'];
        $xml = $this->render('pricemania', $out);
        self::assertStringContainsString('<manufacturer>EXAMPLE STUDIO</manufacturer>', $xml);
        self::assertStringContainsString('<availability>100</availability>', $xml);
        self::assertStringContainsString('<price>25.00</price>', $xml);
        self::assertStringContainsString('<DeliveryTime>NO</DeliveryTime>', $this->render('compari_ro', $out));
        self::assertStringContainsString('<internal_product_id>CUP-42</internal_product_id>', $this->render('nabava'));
        $easy = $this->render('easyplatform');
        self::assertStringContainsString('<g:price>30.20</g:price>', $easy);
        self::assertStringContainsString('<g:sale_price>25.00</g:sale_price>', $easy);
        $this->reject('easyplatform', str_replace('30.20', '30.20 EUR', $easy));
        $csv = $this->render('applovin', $out + ['sale_price_effective_date' => '2032-06-01T08:30+02:00/2032-07-02T12:45Z']);
        [$header, $line] = explode("\r\n", $csv);
        self::assertSame('id,itemId,name,isAvailable,price,salePrice,primaryImageUrl,webUrl,salePriceStartDate,salePriceEndDate', $header);
        $offer = array_combine(explode(',', $header), str_getcsv($line, ',', '"', ''));
        self::assertSame('false', $offer['isAvailable']);
        self::assertSame('2032-06-01T06:30:00', $offer['salePriceStartDate']);
        self::assertSame('2032-07-02T12:45:00', $offer['salePriceEndDate']);
        self::assertSame('25.00', $offer['salePrice']);
        $this->reject('applovin', str_replace('"false"', '"in stock"', $csv));
        $this->reject('applovin', str_replace($offer['salePriceEndDate'], '', $csv));
        self::assertStringContainsString('"true","30.20",""', $this->render('applovin', ['sale_price' => '', 'sale_price_effective_date' => '']));
    }

    public function testShippingXmlRequiresTheDeclaredCountryAndAmount(): void
    {
        $tested = 0;
        foreach (Presets::all() as $code => $preset) {
            if (!isset($preset['rules']['shipping'])) {
                continue;
            }
            $country = $preset['rules']['shipping'];
            $amount = '2.35 ' . $preset['currency'];
            $xml = $this->render($code, ['shipping_cost' => $amount]);
            $dom = new DOMDocument();
            self::assertTrue($dom->loadXML($xml, LIBXML_NONET));
            $shipping = $dom->getElementsByTagNameNS(Layout::GOOGLE_NAMESPACE, 'shipping')->item(0);
            self::assertSame($country, $shipping->getElementsByTagNameNS(Layout::GOOGLE_NAMESPACE, 'country')->item(0)->textContent);
            self::assertSame($amount, $shipping->getElementsByTagNameNS(Layout::GOOGLE_NAMESPACE, 'price')->item(0)->textContent);
            $this->reject($code, str_replace(">$country<", '>XX<', $xml));
            $this->reject($code, str_replace($amount, '2.35 XYZ', $xml));
            $this->reject($code, str_replace('<g:country>', '<g:country>XX</g:country><g:country>', $xml));
            ++$tested;
        }
        self::assertGreaterThanOrEqual(9, $tested);
    }

    public function testLegacyAndCurrentRssNamespacesDoNotLeakAcrossServices(): void
    {
        $xml = $this->render('synerise');
        self::assertStringContainsString('xmlns:c="' . Layout::CUSTOM_NAMESPACE . '"', $xml);
        self::assertStringContainsString('<title>Café 茶杯</title>', $xml);
        self::assertStringContainsString('<g:availability>in stock</g:availability>', $xml);
        $this->reject('synerise', str_replace(Layout::CUSTOM_NAMESPACE, 'urn:bad', $xml));
        $this->reject('synerise', str_replace(['<title>Café 茶杯</title>'], ['<g:title>Café 茶杯</g:title>'], $xml));
        self::assertStringContainsString('<g:availability>in_stock</g:availability>', $this->render('flowbox'));
        self::assertStringContainsString('<g:title>Café 茶杯</g:title>', $this->render('kelkoo_direct'));
        self::assertStringContainsString('<g:availability>in stock</g:availability>', $this->render('cj_direct'));
    }

    private function render(string $code, array $changes = []): string
    {
        $stream = tmpfile();
        $format = Presets::get($code)['format'];
        try {
            $writer = new Writer();
            $writer->open($stream, $code, $format, 'Example', 'https://example.test/');
            $writer->write($changes + Offer::forTemplate($code));
            $writer->close();
            (new Verifier())->verify(stream_get_meta_data($stream)['uri'], $code, $format, 1);
            rewind($stream);
            return stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private function reject(string $code, string $contents): void
    {
        $stream = tmpfile();
        try {
            fwrite($stream, $contents);
            fflush($stream);
            (new Verifier())->verify(stream_get_meta_data($stream)['uri'], $code, Presets::get($code)['format'], 1);
            self::fail('Corrupt file passed verification for ' . $code);
        } catch (LocalizedException $exception) {
            self::assertNotEmpty($exception->getMessage());
        } finally {
            fclose($stream);
        }
    }
}
