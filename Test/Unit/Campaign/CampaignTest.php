<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Campaign;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Campaign\Campaign;
use KramKit\ProductFeed\Model\Campaign\Metrics;
use KramKit\ProductFeed\Model\Campaign\Report;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Service;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class CampaignTest extends TestCase
{
    public function testKeepsVariantQueryAndExistingTagsUnlessReplacementIsEnabled(): void
    {
        $profile = Campaign::normalize([
            'utm_source' => 'Merchant Français',
            'utm_medium' => 'shopping',
            'utm_id' => '0',
            'campaign_fragment' => 'détails',
            'campaign_label' => '0',
            'campaign_tag' => 'winter',
        ]);
        $offer = [
            'id' => 'T-1', 'title' => 'Chemise',
            'link' => 'https://example.com/shirt?color=8&x=one%20two&%75tm_source=old&utm_source=older#sizes',
            'custom_label_0' => 'best_seller',
        ];
        $result = (new Campaign($profile))->apply($offer);
        self::assertSame(
            'https://example.com/shirt?color=8&x=one%20two&%75tm_source=old'
                . '&utm_source=older&utm_medium=shopping&utm_id=0#sizes',
            $result['link']
        );
        self::assertSame('best_seller', $result['custom_label_0']);

        $profile['campaign_overwrite'] = '1';
        $result = (new Campaign($profile))->apply($offer);
        self::assertSame(
            'https://example.com/shirt?color=8&x=one%20two&utm_source=Merchant%20Fran%C3%A7ais'
                . '&utm_medium=shopping&utm_id=0#d%C3%A9tails',
            $result['link']
        );
        self::assertSame('winter', $result['custom_label_0']);
        self::assertSame($offer, (new Campaign([]))->apply($offer));
    }

    public function testVariantUsesProductDataAndKeepsGroupsTogether(): void
    {
        $settings = [
            'experiment_key' => 'winter-1', 'experiment_title' => '{brand} {title} ({color})',
            'utm_content' => 'titles-{cohort}', 'campaign_label' => '1', 'campaign_tag' => 'winter',
        ];
        $campaign = new Campaign(Campaign::normalize($settings));
        $offer = [
            'id' => 'T-1', 'title' => '青いシャツ', 'link' => 'https://example.com/shirt?color=8',
            'brand' => 'Marque', 'color' => '青',
        ];
        for ($index = 0; $index < 100; ++$index) {
            $offer['item_group_id'] = 'G-' . $index;
            if ($campaign->cohort($offer) === 'variant') {
                break;
            }
        }
        self::assertSame('variant', $campaign->cohort($offer));
        self::assertSame('variant', $campaign->cohort(array_replace($offer, ['id' => 'T-2'])));
        $result = $campaign->apply($offer);
        self::assertSame('Marque 青いシャツ (青)', $result['title']);
        self::assertSame('https://example.com/shirt?color=8&utm_content=titles-variant', $result['link']);
        self::assertSame('winter-variant', $result['custom_label_1']);
        self::assertSame($offer['title'], $campaign->apply(array_replace($offer, ['color' => '']))['title']);
        self::assertSame($offer['title'], $campaign->apply(array_replace($offer, [
            'brand' => str_repeat('山', 100),
            'color' => str_repeat('青', 45),
        ]))['title']);

        $perSku = new Campaign(Campaign::normalize($settings + ['experiment_split' => 'sku']));
        self::assertSame($perSku->cohort($offer), $perSku->cohort(array_diff_key($offer, ['item_group_id' => true])));
        self::assertNotSame($perSku->assignmentUnit($offer), $perSku->assignmentUnit(['id' => 'T-2']));
    }

    public function testRejectsInventedVariantCopyAndMissingLayoutField(): void
    {
        foreach (
            [
            ['experiment_key' => 'test', 'experiment_title' => '{title} Best Deal {brand}'],
            ['experiment_key' => 'test', 'experiment_title' => '{title} {missing}'],
            ['experiment_key' => 'test', 'experiment_title' => '{title} {title}'],
            ['experiment_key' => 'test'],
            ['utm_content' => '{cohort}'],
            ['campaign_tag' => 'only-tag'],
            ['channel' => 'google', 'format' => 'xml', 'experiment_key' => 'test',
                'experiment_title' => '{title} {brand}',
                'layout' => '{"fields":{"id":"id","title":"title","description":"description","link":"link",'
                    . '"image_link":"image_link","availability":"availability",'
                    . '"condition":"condition","price":"price"}}'],
            ] as $settings
        ) {
            try {
                Campaign::normalize($settings);
                self::fail('Invalid campaign settings were accepted.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testSummarizesMatchedMetricsWithTheirOwnDenominatorsAndCurrencies(): void
    {
        $report = $this->summarize(
            [
                ['id' => 's1', 'item_group_id' => 'g1'], ['id' => 's2', 'item_group_id' => 'g1'],
                ['id' => 's3'], ['id' => 's4'], ['id' => 's5'],
            ],
            "sku,impressions,clicks,revenue,spend,currency\n"
            . "s1,100,5,12,4,EUR\ns2,30,,10,,EUR\ns3,,3,9,3,USD\ns4,0,0,,0,EUR\nunknown,12,2,,,\n"
        );
        $cohort = $report['cohorts']['all'];
        self::assertSame(1, $report['unmatched_metric_offers']);
        self::assertSame(5, $cohort['offers']);
        self::assertSame(4, $cohort['assignment_units']);
        self::assertSame(4, $cohort['offers_with_metrics']);
        self::assertSame(3, $cohort['offers_with_impressions']);
        self::assertSame(3, $cohort['offers_with_clicks']);
        self::assertSame(2, $cohort['offers_with_ctr_inputs']);
        self::assertSame(130, $cohort['impressions']);
        self::assertSame(8, $cohort['clicks']);
        self::assertSame(5.0, $cohort['ctr_percent']);
        self::assertSame(22.0, $cohort['money_by_currency']['EUR']['revenue']);
        self::assertSame(3.0, $cohort['money_by_currency']['EUR']['roas']);
        self::assertSame(3.0, $cohort['money_by_currency']['USD']['roas']);
    }

    public function testMissingValuesRemainUnavailable(): void
    {
        $report = $this->summarize([['id' => 's1']], "sku,impressions,revenue,spend,currency\ns1,0,0,0,EUR\n");
        $cohort = $report['cohorts']['all'];
        self::assertSame(0, $cohort['impressions']);
        self::assertNull($cohort['clicks']);
        self::assertNull($cohort['ctr_percent']);
        self::assertSame(0.0, $cohort['money_by_currency']['EUR']['revenue']);
        self::assertNull($cohort['money_by_currency']['EUR']['roas']);
    }

    public function testVerifiedPublicationMetadataDeterminesCohortsForGoogleMetrics(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'feed-');
        file_put_contents($file, "{\"id\":\"s1\",\"item_group_id\":\"g1\"}\n");
        $run = [
            'profile_id' => 42, 'revision' => 3, 'finished_at' => '2027-04-01 07:00:00',
            'summary' => ['channel' => 'google', 'campaign_assignment' => ['experiment_key' => 'published-test']],
        ];
        $profiles = $this->createMock(Profiles::class);
        $profiles->expects(self::once())->method('locked')->with(42)
            ->willReturnCallback(static fn(int $id, callable $action): array => $action([
                'published_id' => 16, 'revision' => 4, 'definition' => ['experiment_key' => 'pending-test'],
            ]));
        $profiles->expects(self::once())->method('run')->with(16)->willReturn($run);
        $files = $this->createMock(Artifacts::class);
        $files->expects(self::once())->method('intact')->with($run)->willReturn(true);
        $files->expects(self::once())->method('path')->with(16, 'offers.jsonl')->willReturn($file);
        $remote = $this->createMock(Service::class);
        $remote->expects(self::once())->method('insights')->with(42, 'google-main', '2027-04-01', '2027-04-05')
            ->willReturn([
                'scope' => 'merchant_account', 'from' => '2027-04-01', 'to' => '2027-04-05', 'truncated' => true,
                'rows' => [
                    ['sku' => 's1', 'impressions' => '6', 'clicks' => '1'],
                    ['sku' => 's1', 'impressions' => '4', 'clicks' => '1'],
                ],
            ]);
        try {
            $report = new Report($profiles, $files, $remote);
            $result = $report->run(42, null, 'google-main', '2027-04-01', '2027-04-05');
        } finally {
            unlink($file);
        }
        $publishedCampaign = new Campaign($run['summary']['campaign_assignment']);
        $cohort = $publishedCampaign->cohort(['id' => 's1', 'item_group_id' => 'g1']);
        self::assertSame('published-test', $result['experiment_key']);
        self::assertSame(3, $result['revision']);
        self::assertSame(16, $result['published_run_id']);
        self::assertTrue($result['metrics_source']['truncated']);
        self::assertSame(1, $result['cohorts'][$cohort]['offers_with_metrics']);
        self::assertSame(20.0, $result['cohorts'][$cohort]['ctr_percent']);
        self::assertSame([], $result['cohorts'][$cohort]['money_by_currency']);
    }

    private function summarize(array $offers, string $csv): array
    {
        $stream = fopen('php://temp', 'w+b');
        $file = tempnam(sys_get_temp_dir(), 'feed-');
        try {
            foreach ($offers as $offer) {
                fwrite($stream, json_encode($offer, JSON_THROW_ON_ERROR) . "\n");
            }
            rewind($stream);
            file_put_contents($file, $csv);
            return Report::summarize($stream, new Campaign([]), Metrics::csv($file));
        } finally {
            fclose($stream);
            unlink($file);
        }
    }
}
