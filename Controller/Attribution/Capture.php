<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Attribution;

use KramKit\ProductFeed\Model\Attribution\Links;
use KramKit\ProductFeed\Model\Attribution\Visit;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Capture implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly RawFactory $result,
        private readonly StoreManagerInterface $stores,
        private readonly Links $links,
        private readonly Visit $visit,
        private readonly LoggerInterface $logger
    ) {
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        if (!$request instanceof Http || !$request->isPost() || !$request->isSecure()
            || $request->getHeader('X-Requested-With') !== 'XMLHttpRequest') {
            return false;
        }
        $site = $request->getHeader('Sec-Fetch-Site');
        $origin = $this->links->storeOrigin((int)$this->stores->getStore()->getId());
        return (!$site || $site === 'same-origin') && $origin !== null && $request->getHeader('Origin') === $origin;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->response(403));
    }

    public function execute(): Raw
    {
        $token = $this->request->getPostValue('token', '');
        if (!is_string($token) || strlen($token) > 650) {
            return $this->response(204);
        }
        try {
            $this->visit->capture((int)$this->stores->getStore()->getId(), $this->request, $token);
        } catch (\Throwable $error) {
            $this->logger->warning('Product feed attribution could not record the landing.', ['type' => $error::class]);
        }
        return $this->response(204);
    }

    private function response(int $status): Raw
    {
        return $this->result->create()
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHttpResponseCode($status)
            ->setContents('');
    }
}
