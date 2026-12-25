<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Optimization;

use KramKit\ProductFeed\Model\Enrichment\CopyApi;
use KramKit\ProductFeed\Model\Enrichment\CopyFacts;
use KramKit\ProductFeed\Model\Enrichment\Suggestions;
use KramKit\ProductFeed\Model\Optimization\Recommendations;
use PHPUnit\Framework\TestCase;

final class RecommendationsTest extends TestCase
{
    public function testLocalModesUseOnlySafePublishedContent(): void
    {
        $api = $this->createMock(CopyApi::class);
        $api->expects(self::never())->method('select');
        $drafts = new Recommendations(new CopyFacts(new Suggestions()), $api);
        $row = ['id' => 'S-400', 'title' => 'Lampe', 'brand' => 'Atelier', 'color' => 'Bleu',
            'description' => 'Éclairage doux. Éclairage doux. Ne convient pas à l’extérieur.'];
        self::assertSame([
            'sku' => 'S-400', 'title' => 'Lampe – Atelier – Bleu', 'description' => '',
            'old_title' => 'Lampe', 'old_description' => $row['description'],
        ], $drafts->draft([$row], 'google', Recommendations::TITLE)[0]);
        self::assertSame('Éclairage doux. Ne convient pas à l’extérieur.',
            $drafts->draft([$row], 'google', Recommendations::DESCRIPTION)[0]['description']);
        $row['description'] .= ' Visit https://example.test.';
        self::assertSame([], $drafts->draft([$row], 'google', Recommendations::DESCRIPTION));
    }

    public function testProviderReceivesOnlySafeFactsForEligibleRows(): void
    {
        $api = $this->createMock(CopyApi::class);
        $api->expects(self::once())->method('select')->with(self::callback(static function (array $facts): bool {
            self::assertCount(1, $facts);
            self::assertSame(0, $facts[0]['item']);
            self::assertSame(['title' => 'Lamp', 'brand' => 'Maison'], (array)$facts[0]['title_facts']);
            self::assertSame(['Soft light.'], $facts[0]['description_sentences']);
            return true;
        }))->willReturn([['item' => 0, 'title_order' => ['title', 'brand'], 'description_sentences' => []]]);
        $drafts = new Recommendations(new CopyFacts(new Suggestions()), $api);
        $result = $drafts->draft([
            ['id' => 'unsafe-01', 'title' => 'https://example.test'],
            ['id' => 'S-900', 'gtin' => '123456789012', 'title' => 'Lamp', 'brand' => 'Maison',
                'description' => 'Soft light. Visit https://example.test. Use product S-900.'],
        ], 'google', Recommendations::OPENAI);
        self::assertSame('S-900', $result[0]['sku']);
        self::assertSame('Lamp – Maison', $result[0]['title']);
    }
}
