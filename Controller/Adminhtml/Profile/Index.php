<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::view';

    public function __construct(Action\Context $context, private readonly Workspace $workspace)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            return $this->workspace->page((int)$this->getRequest()->getParam('id'));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->workspace->page(0);
        }
    }
}
