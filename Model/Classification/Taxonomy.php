<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Classification;

use Magento\Framework\Exception\LocalizedException;

final class Taxonomy
{
    private const MAX_BYTES = 4194304;
    private const MAX_ENTRIES = 15000;

    public function load(string $path): array
    {
        $path = realpath($path);
        $stream = $path !== false && is_file($path) ? @fopen($path, 'rb') : false;
        if (!$stream) {
            throw new LocalizedException(__('Open a readable local Google taxonomy text file.'));
        }
        try {
            $data = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($data === false || strlen($data) > self::MAX_BYTES || !mb_check_encoding($data, 'UTF-8')) {
            throw new LocalizedException(__('Use a UTF-8 Google taxonomy file of up to 4 MiB.'));
        }
        $sha256 = hash('sha256', $data);
        if (str_starts_with($data, "\xef\xbb\xbf")) {
            $data = substr($data, 3);
        }
        $categories = [];
        foreach (preg_split('/\r\n|\r|\n/', $data) as $number => $raw) {
            $line = trim($raw, " \t");
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!preg_match('/\A([1-9][0-9]{0,9})[ \t]+-[ \t]+([^\p{C}]{1,512})\z/u', $line, $match)) {
                throw new LocalizedException(__('Check the ID and category path on taxonomy line %1.', $number + 1));
            }
            [, $id, $label] = $match;
            $parts = array_map('trim', explode('>', $label));
            if (in_array('', $parts, true) || isset($categories[$id])) {
                throw new LocalizedException(__('Check empty paths and repeated IDs on taxonomy line %1.', $number + 1));
            }
            $categories[$id] = $parts;
            if (count($categories) > self::MAX_ENTRIES) {
                throw new LocalizedException(__('Limit the Google taxonomy file to 15,000 categories.'));
            }
        }
        if (!$categories) {
            throw new LocalizedException(__('Supply a Google taxonomy file with numeric IDs and category paths.'));
        }
        return ['categories' => $categories, 'sha256' => $sha256];
    }
}
