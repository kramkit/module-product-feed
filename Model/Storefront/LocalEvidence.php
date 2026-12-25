<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use RuntimeException;

final class LocalEvidence
{
    public function read(string $path, int $limit): string
    {
        $resolved = $path !== '' && !str_contains($path, "\0") && !str_contains($path, '://') && !is_link($path)
            ? realpath($path)
            : false;
        if ($resolved === false || !is_file($resolved) || !is_readable($resolved)) {
            throw new RuntimeException('Provide a readable local regular file for the evidence.');
        }

        $file = @fopen($resolved, 'rb');
        if (!$file) {
            throw new RuntimeException('Could not open the local evidence file.');
        }
        try {
            $stat = fstat($file);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > $limit) {
                throw new RuntimeException('The local evidence file exceeds the byte limit or is not a regular file.');
            }
            $bytes = stream_get_contents($file, $limit + 1);
            if ($bytes === false || strlen($bytes) > $limit) {
                throw new RuntimeException('Could not read the local evidence within the byte limit.');
            }
            return $bytes;
        } finally {
            fclose($file);
        }
    }
}
