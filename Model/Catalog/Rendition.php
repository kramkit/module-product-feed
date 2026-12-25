<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Catalog;

use Magento\Catalog\Model\Product\ImageFactory;
use Magento\Framework\Exception\LocalizedException;

/** Preserve the feed store's secure media origin when Magento generates the cache or CDN suffix. */
final class Rendition
{
    public const SIZES = [0, 600, 800, 1000, 1200, 1600, 2000];

    public function __construct(private readonly ImageFactory $images)
    {
    }

    public function url(string $file, string $base, int $edge): string
    {
        $parts = explode('/', $file);
        if ($edge <= 0 || !in_array($edge, self::SIZES, true) || array_intersect($parts, ['', '.', '..'])
            || str_contains($file, '\\') || preg_match('/[\x00-\x1f\x7f?#]/', $file)
            || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new LocalizedException(__('Check the image size and use a JPEG, PNG or WebP product image.'));
        }
        $encoded = implode('/', array_map('rawurlencode', $parts));
        try {
            $image = $this->images->create();
            $image->setDestinationSubdir('image')->setWidth($edge)->setHeight($edge)
                ->setKeepAspectRatio(true)->setKeepFrame(false)->setKeepTransparency(true)
                ->setConstrainOnly(true)->setBaseFile('/' . $file);
            if ($image->isBaseFilePlaceholder()) {
                return '';
            }
            $url = $image->getUrl();
            $query = parse_url($url, PHP_URL_QUERY);
            if (is_string($query)) {
                parse_str($query, $options);
                if (($options['width'] ?? '') === (string)$edge && ($options['height'] ?? '') === (string)$edge) {
                    return $base . $encoded . '?' . $query;
                }
            }
            if (!preg_match('~/cache/([a-f0-9]{32,64})/~D', (string)parse_url($url, PHP_URL_PATH), $match)) {
                throw new \RuntimeException('Unrecognized catalog image cache URL.');
            }
            if (!$image->isCached()) {
                $image->resize()->saveFile();
            }
            return $base . 'cache/' . $match[1] . '/' . $encoded;
        } catch (\Throwable $error) {
            throw new LocalizedException(__('Product image resizing failed. Check the media storage and image adapter.'));
        }
    }
}
