<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Channel;

use KramKit\ProductFeed\Model\Channel\AuditedRow;
use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use Magento\Framework\Exception\LocalizedException;
use KramKit\ProductFeed\Test\Fixture\Offer;
use PHPUnit\Framework\TestCase;

final class PresetsTest extends TestCase
{
    public function testValidatedRowsCannotBeReusedForAnotherLayout(): void
    {
        $checked = AuditedRow::check(new Auditor(), Offer::forTemplate('google'), 'google', 'csv', '');
        $this->expectException(\LogicException::class);
        $checked->output('google', 'csv', '{"delimiter":"|"}');
    }

    public function testEveryPresetUsesKnownFieldsAndVerifiesItsDefaultOutput(): void
    {
        $presets = Presets::all();
        self::assertGreaterThan(130, count(array_filter($presets, static fn(array $preset) => $preset['support'] === 'direct')));
        foreach ($presets as $code => $preset) {
            self::assertSame([], array_diff(array_keys($preset['fields']), Layout::availableFields()), $code);
            self::assertSame([], array_diff($preset['required'], array_keys($preset['fields'])), $code);
            $row = Offer::forTemplate($code);
            $auditor = new Auditor();
            foreach ($preset['direct_formats'] ?: [$preset['format']] as $format) {
                $findings = $auditor->inspect($row, $code, '', $format);
                self::assertNotContains('error', array_column($findings, 'severity'), $code . ' ' . $format . json_encode($findings));
                $checked = AuditedRow::check($auditor, $row, $code, $format, '');
                self::assertSame($findings, $checked->findings);
                self::assertSame(
                    array_intersect_key(Fields::forOutput($row, $code), Layout::resolve($code, $format, '')['fields']),
                    $checked->output($code, $format, ''), $code . ' ' . $format
                );
                [$stream, $path] = $this->write($code, $format, $row);
                try {
                    (new Verifier())->verify($path, $code, $format, 1);
                    self::assertGreaterThan(0, fstat($stream)['size']);
                } finally {
                    fclose($stream);
                }
            }
            foreach ($preset['required'] as $field) {
                $incomplete = $row;
                unset($incomplete[$field]);
                $rejected = $auditor->inspect($incomplete, $code, '', $preset['format']);
                self::assertNotEmpty(array_filter($rejected, static fn(array $issue) =>
                    $issue['field'] === $field && $issue['severity'] === 'error'), $code . ' must require ' . $field);
            }
        }
    }

    public function testCustomFieldsRoundTripInAllFormatsAndCorruptionIsRejected(): void
    {
        $fields = '{"title":"name","id":"sku","description":"details"}';
        $offer = array_replace(Offer::base(), ['title' => '=Café 茶杯']);
        foreach (Presets::formats() as $format => $label) {
            $layout = $format === 'xml'
                ? '{"root":"StockList","item":"Offer","fields":' . $fields . '}'
                : '{"fields":' . $fields . '}';
            [$stream, $path] = $this->write('custom', $format, $offer, $layout);
            try {
                (new Verifier())->verify($path, 'custom', $format, 1, $layout);
                $payload = file_get_contents($path);
                self::assertStringNotContainsString('example.test/cup', $payload, $format);
                if (in_array($format, ['csv', 'tsv'], true)) {
                    $delimiter = $format === 'csv' ? ',' : "\t";
                    self::assertStringStartsWith(implode($delimiter, ['name', 'sku', 'details']) . "\r\n", $payload);
                    self::assertStringContainsString("'=Café 茶杯", $payload);
                } elseif ($format === 'xml') {
                    self::assertStringContainsString('<StockList>', $payload);
                    self::assertStringContainsString('<Offer>', $payload);
                    self::assertStringContainsString('<name>=Café 茶杯</name>', $payload);
                    self::assertLessThan(strpos($payload, '<sku>'), strpos($payload, '<name>'));
                } else {
                    self::assertStringContainsString('"name":"=Café 茶杯","sku":"CUP-42","details":', $payload);
                }
                $this->assertVerificationFails($path, $format, 2, $layout);
                ftruncate($stream, 0);
                rewind($stream);
                fwrite($stream, substr($payload, 0, -2));
                fflush($stream);
                $this->assertVerificationFails($path, $format, 1, $layout);
            } finally {
                fclose($stream);
            }
        }
    }

    public function testDocumentedChannelSpecificValuesAreSerialized(): void
    {
        $offer = Offer::base() + [
            'brand' => 'Example', 'price' => '39.99 EUR', 'sale_price' => '29.99 EUR',
            'certification' => 'EC:EPREL:123456', 'shipping_cost' => '0.00 EUR', 'shipping_time' => '2 days',
            'additional_image_link' => 'https://example.test/a.jpg,https://example.test/b.jpg',
        ];
        foreach ([
            ['google_certification', 'xml', '<g:certification_code>123456</g:certification_code>'],
            ['google_certification', 'xml', '<g:additional_image_link>https://example.test/b.jpg</g:additional_image_link>'],
            ['tiktok', 'csv', "sku_id,title,description,availability,condition,price,link,image_link,brand,"],
            ['tiktok', 'csv', '"in stock"'],
            ['idealo', 'csv', '"29.99","0.00","2 days"'],
        ] as [$channel, $format, $expected]) {
            [$stream, $path] = $this->write($channel, $format, $offer);
            try {
                self::assertStringContainsString($expected, file_get_contents($path), $channel);
            } finally {
                fclose($stream);
            }
        }
    }

    public function testRejectsUnsafeOrIncompleteOutputLayouts(): void
    {
        foreach ([
            ['xml', '{"root":"foo xmlns:x","fields":{"id":"sku"}}'],
            ['xml', '{"fields":{"id":"g:sku"}}'],
            ['tsv', '{"fields":{"id":"=sku"}}'],
            ['json', '{"fields":{"id":"sku","title":"SKU"}}'],
            ['jsonl', '{"fields":{"id":"sku","arbitrary_attribute":"screen"}}'],
            ['csv', '{"fields":{"title":"name"}}'],
        ] as [$format, $layout]) {
            try {
                Presets::layout('custom', $format, $layout);
                self::fail('Accepted layout: ' . $layout);
            } catch (LocalizedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAuditsIdentifyConflictsWithoutInventingIdentifiers(): void
    {
        $offer = Offer::base() + [
            'brand' => 'Example Studio', 'gtin' => '00000000', 'identifier_exists' => 'no', 'price' => '10.00 EUR',
            'unit_pricing_measure' => '25 ml', 'unit_pricing_base_measure' => '100 g',
        ];
        $findings = (new Auditor())->inspect($offer, 'google_unit_pricing');
        self::assertSame(
            ['invalid_gtin_format', 'conflicting_identifier_exists', 'unit_measure_mismatch'],
            array_column($findings, 'code')
        );
        $normalized = Fields::normalized($offer, 'google_unit_pricing');
        self::assertSame('CUP-42', $normalized['id']);
        self::assertArrayNotHasKey('gtin', $normalized);
        self::assertArrayNotHasKey('mpn', $normalized);
        $offer['availability'] = 'preorder';
        self::assertContains('missing_availability_date', array_column((new Auditor())->inspect($offer, 'google'), 'code'));
        self::assertContains('unexpected_currency', array_column((new Auditor())->inspect($offer, 'heureka'), 'code'));
    }

    public function testVerifierRejectsUnexpectedXmlNodes(): void
    {
        foreach ([
            '<!DOCTYPE products [<!ENTITY e SYSTEM "file:///etc/hosts">]><products><product><id>&e;</id></product></products>',
            '<products><product><id>1</id><unexpected>text</unexpected></product></products>',
            '<products><elsewhere><product><id>1</id></product></elsewhere></products>',
        ] as $xml) {
            $stream = tmpfile();
            self::assertIsResource($stream);
            try {
                fwrite($stream, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $xml);
                fflush($stream);
                $this->assertVerificationFails(stream_get_meta_data($stream)['uri'], 'xml', 1, '');
            } finally {
                fclose($stream);
            }
        }
    }

    private function assertVerificationFails(string $path, string $format, int $count, string $layout): void
    {
        try {
            (new Verifier())->verify($path, 'custom', $format, $count, $layout);
            self::fail('Accepted corrupted output for ' . $format);
        } catch (LocalizedException) {
            $this->addToAssertionCount(1);
        }
    }

    private function write(string $channel, string $format, array $row, string $layout = ''): array
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        $writer = new Writer();
        $writer->open($stream, $channel, $format, 'Example Catalog', 'https://example.test/', $layout);
        $writer->write($row);
        $writer->close();

        return [$stream, stream_get_meta_data($stream)['uri']];
    }
}
