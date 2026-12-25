<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Publication;

use KramKit\ProductFeed\Model\Channel\Auditor;
use KramKit\ProductFeed\Model\Channel\Discovery;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Channel\Verifier;
use KramKit\ProductFeed\Model\Channel\Writer;
use KramKit\ProductFeed\Model\Compression;
use KramKit\ProductFeed\Model\Publication\Quality;
use KramKit\ProductFeed\Model\Publication\Schedule;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class OperationsTest extends TestCase
{
    private const PROFILE = [
        'interval' => 0, 'interval_minutes' => 0, 'schedule_days' => '7, 7', 'schedule_zone' => 'Europe/Paris',
        'schedule_times' => '02:30, 02:30', 'channel' => 'google', 'format' => 'xml', 'layout' => '',
    ];

    public function testScheduleSkipsGapsAvoidsRepeatedHoursAndHonorsCalendarDays(): void
    {
        $schedule = Schedule::normalize(self::PROFILE);
        self::assertSame('7', $schedule['schedule_days']);
        self::assertSame('02:30', $schedule['schedule_times']);
        self::assertSame('2026-04-05 00:30:00', Schedule::next($schedule, strtotime('2026-03-28 23:00 UTC')));
        $first = Schedule::next($schedule, strtotime('2026-10-24 22:00 UTC'));
        self::assertContains($first, ['2026-10-25 00:30:00', '2026-10-25 01:30:00']);
        self::assertSame('2026-11-01 01:30:00', Schedule::next($schedule, strtotime($first . ' UTC')));
        self::assertNull(Schedule::next(['interval' => 0], 0));
        self::assertSame('1970-01-01 00:15:00', Schedule::next(['interval' => 0, 'interval_minutes' => 15], 0));
    }

    public function testInvalidCalendarsAndUnknownCoverageTargetsFailAtSave(): void
    {
        foreach ([
            ['schedule_zone' => '+02:00'], ['schedule_days' => '1,0'], ['schedule_times' => '24:00'],
            ['schedule_times' => '3:70'], ['interval_minutes' => 5], ['interval' => 1],
        ] as $change) {
            $this->reject(static fn() => Schedule::normalize($change + self::PROFILE));
        }
        foreach (['bad', 'id=101', 'link=-1', 'warehouse_id=90', "gtin=30\ngtin=60"] as $bad) {
            $this->reject(static fn() => Quality::normalize(['quality_limits' => $bad] + self::PROFILE));
        }
    }

    public function testCoverageRejectsInvalidOptionalValuesAndHonorsEquality(): void
    {
        $quality = new Quality(Quality::normalize(['quality_limits' => "brand=50\ngtin=51"] + self::PROFILE));
        $quality->observe(['brand' => 'Éditions', 'gtin' => '9780471117094'], []);
        $quality->observe(['brand' => 'Other', 'gtin' => '000'], [['field' => 'brand', 'severity' => 'error']]);
        $summary = $quality->finish(['reason' => 'Original.']);
        self::assertSame(['gtin' => 51], $summary['quality']['below']);
        self::assertSame(1, $summary['quality']['valid']['brand']);
        self::assertSame(1, $summary['quality']['valid']['gtin']);
        self::assertStringContainsString('Original.', $summary['reason']);
    }

    public function testDiscoveryUploadChecksTypesAndCoherentVariantSelections(): void
    {
        $row = ['item_id' => 'A1', 'title' => 'Cup', 'description' => 'Tall cup', 'url' => 'https://shop.example/cup',
            'brand' => 'Studio', 'seller_name' => 'Company', 'image_url' => 'https://shop.example/cup.jpg',
            'availability' => 'in_stock', 'price' => '19.95 USD', 'target_countries' => 'US, CA',
            'group_id' => 'CUP', 'color' => 'Blue', 'size' => 'L',
            'additional_image_urls' => 'https://shop.example/2.jpg,https://shop.example/3.jpg'];
        $record = Discovery::record($row);
        $valid = static function (array $data): bool {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            return Discovery::verify(json_decode($json, false, 4, JSON_THROW_ON_ERROR), $json);
        };
        self::assertTrue($valid($record));
        self::assertSame(['US', 'CA'], $record['target_countries']);
        self::assertSame('L', $record['variant_dict']->size);
        self::assertCount(2, $record['additional_image_urls']);
        foreach ([
            ['listing_has_variations' => 'true'], ['group_id' => 'A1'], ['variant_dict' => ['size' => 'S']],
            ['target_countries' => 'US'], ['target_countries' => ['US', 'US']], ['target_countries' => ['XX']],
            ['target_countries' => [['US']]], ['seller_name' => ''], ['price' => 20], ['extra' => 'field'],
        ] as $change) {
            self::assertFalse($valid($change + $record));
        }
        $group = new Discovery();
        $item = ['item_group_id' => 'A', 'color' => 'Blue'];
        self::assertSame([], $group->inspectGroup($item, null));
        self::assertNotEmpty($group->inspectGroup($item, null));
        self::assertNotEmpty($group->inspectGroup(['size' => 'L'] + $item, null));
        self::assertSame([], $group->inspectGroup(['color' => 'Red'] + $item, null));
        self::assertContains('missing_variant_attributes', array_column(
            (new Auditor())->inspect(['item_group_id' => 'group'], 'chatgpt'), 'code'
        ));
        $this->reject(static fn() => Layout::resolve('chatgpt', 'csv', ''));
        $this->reject(static fn() => Layout::resolve('chatgpt', 'jsonl', '{}'));
    }

    public function testCustomDelimitedFilesVerifyAgainstTheSameSeparator(): void
    {
        foreach ([';', '|'] as $delimiter) {
            $layout = json_encode(['delimiter' => $delimiter, 'fields' => ['id' => 'sku', 'title' => 'name']]);
            $stream = tmpfile();
            try {
                $path = stream_get_meta_data($stream)['uri'];
                $writer = new Writer();
                $writer->open($stream, 'custom', 'csv', 'Export', 'https://shop.example/', $layout);
                $writer->write(['id' => '1', 'title' => 'A|B;C']);
                $writer->close();
                fflush($stream);
                self::assertStringStartsWith("sku{$delimiter}name\r\n", file_get_contents($path));
                (new Verifier())->verify($path, 'custom', 'csv', 1, $layout);
                $this->reject(static fn() => (new Verifier())->verify($path, 'custom', 'csv', 1, ''));
            } finally {
                fclose($stream);
            }
        }
        $this->reject(static fn() => Layout::resolve('custom', 'tsv', '{"delimiter":";"}'));
        $this->reject(static fn() => Layout::resolve('custom', 'csv', '{"delimiter":"::"}'));
    }

    public function testGzipStreamPreservesExactFileAndHandlesBlockBoundaries(): void
    {
        foreach (['', str_repeat('x', 65536), str_repeat("Málaga,茶\n", 30000)] as $plain) {
            $stream = fopen('php://memory', 'w+b');
            try {
                fwrite($stream, $plain);
                rewind($stream);
                self::assertSame($plain, gzdecode(implode('', iterator_to_array(Compression::chunks($stream)))));
            } finally {
                fclose($stream);
            }
        }
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            self::fail('Invalid configuration accepted.');
        } catch (LocalizedException $error) {
            self::assertNotEmpty($error->getMessage());
        }
    }
}
