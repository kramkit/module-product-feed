<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Catalog;

use KramKit\ProductFeed\Model\Catalog\Rendition;
use Magento\Catalog\Model\Product\Image;
use Magento\Catalog\Model\Product\ImageFactory;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class RenditionTest extends TestCase
{
    private const BASE = 'https://media.example.org/catalog/product/';
    private const NAME = 'a/b/blue café.jpg';

    public function testCachePathUsesSecureOriginAndOnlyWritesOnMiss(): void
    {
        $hash = str_repeat('b', 32);
        foreach ([false, true] as $cached) {
            $image = $this->image();
            $image->method('getUrl')->willReturn("http://example.org/cache/$hash/" . self::NAME);
            $image->method('isCached')->willReturn($cached);
            $image->expects($cached ? self::never() : self::once())->method('resize')->willReturnSelf();
            $image->expects($cached ? self::never() : self::once())->method('saveFile');
            self::assertSame(self::BASE . "cache/$hash/a/b/blue%20caf%C3%A9.jpg", $this->sizedImageUrl($image));
        }
    }

    public function testStoreTransformationQueryUsesNoLocalWrite(): void
    {
        $image = $this->image();
        $query = '?width=800&height=800&store=default&image-type=image';
        $image->method('getUrl')->willReturn('https://example.org/image.jpg' . $query);
        $image->expects(self::never())->method('resize');
        self::assertSame(self::BASE . 'a/b/blue%20caf%C3%A9.jpg' . $query, $this->sizedImageUrl($image));
    }

    public function testMissingSourceAndInvalidFileAreNeverPublishedAsPlaceholders(): void
    {
        $image = $this->image();
        $image->method('isBaseFilePlaceholder')->willReturn(true);
        $image->expects(self::never())->method('getUrl');
        self::assertSame('', $this->sizedImageUrl($image));
        $factory = $this->createMock(ImageFactory::class);
        $factory->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        (new Rendition($factory))->url('../source.jpg', self::BASE, 800);
    }

    private function sizedImageUrl(Image $image): string
    {
        $factory = $this->createStub(ImageFactory::class);
        $factory->method('create')->willReturn($image);
        return (new Rendition($factory))->url(self::NAME, self::BASE, 800);
    }

    private function image(): Image&\PHPUnit\Framework\MockObject\MockObject
    {
        $image = $this->createMock(Image::class);
        foreach (['setDestinationSubdir' => 'image', 'setWidth' => 800, 'setHeight' => 800,
            'setKeepAspectRatio' => true, 'setKeepFrame' => false, 'setKeepTransparency' => true,
            'setConstrainOnly' => true, 'setBaseFile' => '/' . self::NAME] as $method => $parameter) {
            $image->expects(self::once())->method($method)->with($parameter)->willReturnSelf();
        }
        return $image;
    }
}
