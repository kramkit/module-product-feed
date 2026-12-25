<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use Magento\Framework\Exception\LocalizedException;

final class Compression
{
    /** @param resource $stream */
    public static function chunks($stream): \Generator
    {
        $context = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 4]);
        if (!$context) {
            throw new LocalizedException(__('Could not start the compressed download.'));
        }
        do {
            $bytes = fread($stream, 65536);
            $end = feof($stream);
            if ($bytes === false || ($bytes === '' && !$end)) {
                throw new LocalizedException(__('Cannot read the feed for compression.'));
            }
            $chunk = deflate_add($context, $bytes, $end ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            if ($chunk === false) {
                throw new LocalizedException(__('Could not compress the download.'));
            }
            yield $chunk;
        } while (!$end);
    }
}
