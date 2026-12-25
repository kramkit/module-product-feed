<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Refresh;

use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Refresh\Reader;
use PHPUnit\Framework\TestCase;

final class ReaderTest extends TestCase
{
    public function testPrimaryFeedWithNativeAvailabilitySupportsRefresh(): void
    {
        $reader = (new \ReflectionClass(Reader::class))->newInstanceWithoutConstructor();
        $definition = (new Definition())->defaults(1, []);
        self::assertTrue($reader->supports($definition));
        $definition['layout'] = '{"fields":{"id":"sku","title":"title","description":"description","link":"url",'
            . '"image_link":"image","availability":"stock","price":"regular","sale_price":"sale","item_group_id":"group"}}';
        self::assertTrue($reader->supports($definition));
    }

    public function testProfilesWithDependentOfferLogicRequireFullGeneration(): void
    {
        $reader = (new \ReflectionClass(Reader::class))->newInstanceWithoutConstructor();
        $definition = (new Definition())->defaults(1, []);
        foreach ([
            ['stock' => 'in_stock'],
            ['min_price' => '0'],
            ['max_price' => '20.00'],
            ['category_ids' => '12'],
            ['rules' => '{"transforms":[{"target":"title"}]}'],
            ['channel' => 'google_local_inventory'],
        ] as $change) {
            self::assertFalse($reader->supports($change + $definition));
        }
        foreach (['availability', 'availability_date', 'sale_price_effective_date', 'expiration_date', 'promotion_id'] as $field) {
            $mapped = $definition;
            $mapped['mapping'][$field] = 'feed_override';
            self::assertFalse($reader->supports($mapped), $field);
        }
        $definition['layout'] = '{"fields":{"id":"id","title":"title","description":"description","link":"link",'
            . '"image_link":"image_link","availability":"availability","price":"price","item_group_id":"item_group_id"}}';
        self::assertFalse($reader->supports($definition));
    }
}
