<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Listing\Workflow;
use KramKit\ProductFeed\Model\Remote\Failure;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Listing extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::listings';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly Workflow $workflow
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed('KramKit_ProductFeed::publish')
            && $this->_authorization->isAllowed('KramKit_ProductFeed::manage');
    }

    public function execute()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $post = $request->getPostValue();
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        try {
            $operation = $post['operation'] ?? '';
            $id = filter_var($post['profile'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id || !is_string($operation) || !is_string($post['sku'] ?? null)
                || !is_string($post['connection'] ?? null) || ($operation === 'advance'
                    && (($post['acknowledge'] ?? '') !== '1' || !is_string($post['confirm'] ?? null)))) {
                throw new Failure('invalid_listing_arguments');
            }
            $data = $this->workflow->execute($operation, $id, $post['connection'], $post['sku'],
                $operation === 'advance' ? $post['confirm'] : null);
            return $result->setData(['ok' => true, 'listing' => $data]);
        } catch (Failure $failure) {
            return $result->setData(['ok' => false, 'code' => $failure->reason]);
        } catch (\Throwable) {
            return $result->setData(['ok' => false, 'code' => 'listing_operation_unavailable']);
        }
    }
}
