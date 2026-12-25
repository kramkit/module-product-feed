<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Remote;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Connection;
use KramKit\ProductFeed\Model\Remote\Google;
use KramKit\ProductFeed\Model\Remote\Ledger;
use KramKit\ProductFeed\Model\Remote\Meta;
use KramKit\ProductFeed\Model\Remote\Payload;
use KramKit\ProductFeed\Model\Remote\Service;
use KramKit\ProductFeed\Model\Remote\Upload;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    public function testRollbackDoesNotReachFileOrCatalogTransport(): void
    {
        $settings = $this->createMock(Connection::class);
        $profiles = $this->createMock(Profiles::class);
        $artifacts = $this->createMock(Artifacts::class);
        $locks = $this->createMock(LockManagerInterface::class);
        $ledger = $this->createMock(Ledger::class);
        $google = $this->createMock(Google::class);
        $meta = $this->createMock(Meta::class);
        $upload = $this->createMock(Upload::class);
        $settings->expects($this->once())->method('all')->willReturn(['merchant' => [
            'profile_id' => 5, 'name' => 'merchant', 'type' => 'google', 'fingerprint' => 'local', 'automatic' => true,
        ]]);
        $profiles->method('get')->willReturn(['published_id' => 18, 'definition' => ['channel' => 'google']]);
        $profiles->expects($this->never())->method('locked');
        $artifacts->expects($this->never())->method('path');
        $google->expects($this->never())->method('send');
        $meta->expects($this->never())->method('send');
        $upload->expects($this->never())->method('send');
        $locks->method('lock')->willReturn(true);
        $locks->expects($this->once())->method('unlock');
        $ledger->method('connection')->willReturn(['id' => 2, 'staged_run_id' => 19, 'uploaded_run_id' => null]);
        $ledger->expects($this->once())->method('update')->with(2, ['state' => 'rollback_hold', 'error_code' => 'older_publication']);
        $service = new Service($settings, $profiles, $artifacts, $locks, $ledger, new Payload(), $google, $meta, $upload);
        $service->sync(5, 'merchant', report: false);
    }

    public function testGooglePayloadPreservesSalesAndHighlightsScope(): void
    {
        $builder = new Payload();
        $row = [
            'id' => 'PACK-01', 'title' => 'Café en grains', 'description' => 'Paquet de café.',
            'link' => 'https://example.test/coffee', 'image_link' => 'https://example.test/coffee.jpg',
            'availability' => 'in_stock', 'price' => '8.99 EUR',
            'unit_pricing_measure' => '500 g', 'unit_pricing_base_measure' => '1 kg',
            'sale_price' => '7.99 EUR', 'sale_price_effective_date' => '2026-12-01/2026-12-20',
        ];
        $built = $builder->build('google', $row);
        $this->assertSame(['value' => 500.0, 'unit' => 'g'], $built['unitPricingMeasure']);
        $this->assertSame(['value' => '1', 'unit' => 'kg'], $built['unitPricingBaseMeasure']);
        $this->assertSame('2026-12-20T00:00:00+00:00', $built['salePriceEffectiveDate']['endTime']);
        $same = $builder->build('google', array_replace($row, ['description' => 'Café biologique.']));
        $changed = $builder->build('google', array_replace($row, ['availability' => 'out_of_stock', 'sale_price' => '']));
        $this->assertFalse(Payload::commercialChange(json_encode($built), json_encode($same)));
        $this->assertTrue(Payload::commercialChange(json_encode($built), json_encode($changed)));
    }
}
