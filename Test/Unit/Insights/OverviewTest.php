<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Insights;

use KramKit\ProductFeed\Block\Adminhtml\Dashboard;
use Magento\Framework\Escaper;
use PHPUnit\Framework\TestCase;

final class OverviewTest extends TestCase
{
    public function testOverviewEscapesProfileNamesAndLinksToProfileActions(): void
    {
        $block = $this->createMock(Dashboard::class);
        $block->expects(self::once())->method('getUrl')->with(
            'kramkitfeed/profile/index',
            ['id' => 7, '_fragment' => 'kkfeed-insights']
        )->willReturn('https://example.test/admin/kramkitfeed/profile/index/id/7/#kkfeed-insights');
        $escaper = $this->getMockBuilder(Escaper::class)->onlyMethods(['escapeUrl'])->getMock();
        $escaper->expects(self::once())->method('escapeUrl')->willReturnArgument(0);
        $data = ['insights' => [
            'windows_utc' => [
                'recent' => ['from' => '2026-04-04', 'through' => '2026-04-10'],
                'previous' => ['from' => '2026-03-28', 'through' => '2026-04-03'],
            ],
            'attribution_window_days' => 30,
            'profiles' => [[
                'profile_id' => 7,
                'name' => '<script>Example</script>',
                'status' => 'attention',
                'recent' => ['clicks' => 30, 'orders' => 3],
                'previous' => ['clicks' => 95, 'orders' => 5],
                'coverage' => ['clicks' => 'assessed', 'roas' => 'spend_unavailable'],
                'signals' => [[
                    'title' => 'Recorded clicks fell',
                    'next_step' => 'Check destination approval.',
                    'recent' => 30,
                    'previous' => 95,
                    'unit' => 'clicks',
                ]],
            ]],
        ]];

        ob_start();
        try {
            require dirname(__DIR__, 3) . '/view/adminhtml/templates/insights.phtml';
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString('&lt;script&gt;Example&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('id/7/#kkfeed-insights', $html);
        self::assertStringContainsString('Check destination approval.', $html);
        self::assertStringContainsString('Supply verified spend totals', $html);
    }
}
