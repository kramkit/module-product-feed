<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model;

use Magento\Framework\App\PageCache\NotCacheableInterface;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Exception\LocalizedException;

/** Open before dispatch completes so expiring a run cannot change the bytes during a download. */
class Download extends Http implements NotCacheableInterface
{
    private $stream;
    private bool $gzip = false;

    public function attach(string $path, bool $gzip = false): self
    {
        $this->stream = fopen($path, 'rb');
        if (!$this->stream) {
            throw new LocalizedException(__('The requested file is unavailable.'));
        }
        $this->setHttpResponseCode(200);
        $mime = match (pathinfo($path, PATHINFO_EXTENSION)) {
            'xml' => 'application/xml',
            'json' => 'application/json',
            'jsonl' => 'application/x-ndjson',
            'tsv' => 'text/tab-separated-values',
            default => 'text/csv',
        };
        $this->gzip = $gzip;
        $filename = basename($path) . ($gzip ? '.gz' : '');
        $this->setHeader('Content-Type', $gzip ? 'application/gzip' : $mime . '; charset=UTF-8', true);
        $this->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true);
        $this->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $this->setHeader('X-Content-Type-Options', 'nosniff', true);
        $this->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        $this->setHeader('Referrer-Policy', 'no-referrer', true);
        return $this;
    }

    public function sendResponse()
    {
        try {
            if ($this->gzip) {
                $this->clearHeader('Content-Length');
            } else {
                $this->setHeader('Content-Length', (string)fstat($this->stream)['size'], true);
            }
            $this->sendHeaders();
            if (!$this->request->isHead()) {
                if ($this->gzip) {
                    foreach (Compression::chunks($this->stream) as $chunk) {
                        echo $chunk;
                    }
                } else {
                    fpassthru($this->stream);
                }
            }
        } finally {
            fclose($this->stream);
        }
    }
}
