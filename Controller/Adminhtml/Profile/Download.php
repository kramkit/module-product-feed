<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\DownloadFactory;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Download extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::download';

    public function __construct(
        Action\Context $context,
        private readonly Profiles $profiles,
        private readonly Artifacts $files,
        private readonly DownloadFactory $download
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $run = $this->profiles->run((int)$this->getRequest()->getParam('run'));
            $file = $this->files->download($run, (string)$this->getRequest()->getParam('kind'));
            return $this->download->create()->attach($file, $this->getRequest()->getParam('compression') === 'gzip');
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
    }
}
