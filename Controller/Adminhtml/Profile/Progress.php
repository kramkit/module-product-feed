<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Publication\Control;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Progress extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::view';

    public function __construct(Action\Context $context, private readonly Control $control, private readonly JsonFactory $json)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $id = (int)$this->getRequest()->getParam('id');
        return $this->json->create()->setHeader('Cache-Control', 'private, no-store', true)
            ->setData(['progress' => $this->control->progress($id)]);
    }
}
