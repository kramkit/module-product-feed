<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\File;

use KramKit\ProductFeed\Model\DownloadFactory;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Profiles $profiles,
        private readonly StoreManagerInterface $stores,
        private readonly DownloadFactory $download,
        private readonly RawFactory $raw
    ) {
    }

    public function execute()
    {
        $id = $this->request->getQuery('id');
        $token = $this->request->getQuery('token');
        if ($this->request->isSecure() && is_string($token) && is_string($id) && ctype_digit($id)) {
            try {
                $path = $this->profiles->fetch((int)$id, $token, (int)$this->stores->getStore()->getId());
                return $this->download->create()->attach($path, $this->request->getQuery('compression') === 'gzip');
            } catch (LocalizedException) {
                // Hide the difference between an invalid link and an expired file.
            }
        }
        return $this->raw->create()->setHttpResponseCode(404)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setContents((string)__('Feed unavailable.'));
    }
}
