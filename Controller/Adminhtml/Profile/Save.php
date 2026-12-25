<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::manage';

    public function __construct(
        Action\Context $context,
        private readonly Workspace $workspace,
        private readonly Profiles $profiles,
        private readonly Runner $runner
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    public function execute()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $post = $request->getPostValue();
        $id = (int)($post['id'] ?? 0);
        $revision = (int)($post['revision'] ?? 0);
        $input = (array)($post['definition'] ?? []);
        $action = $post['action'] ?? '';
        try {
            if ($id && $action !== 'copy' && (int)$this->profiles->get($id)['revision'] !== $revision) {
                $this->messageManager->addErrorMessage(__('The profile changed. Review the latest revision.'));
                return $this->resultRedirectFactory->create()->setPath('*/*/index', ['id' => $id]);
            }
            if ($action === 'import') {
                $json = $post['config'] ?? '';
                if (!is_string($json) || strlen($json) > 4194304) {
                    throw new LocalizedException(__('Supply a JSON profile of at most 4 MiB.'));
                }
                try {
                    $imported = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new LocalizedException(__('Check the profile JSON.'));
                }
                if (!is_array($imported) || array_is_list($imported)) {
                    throw new LocalizedException(__('Supply a profile definition object.'));
                }
                $input = $imported;
                $id = 0;
                $action = 'copy';
            }
            if ($action === 'preview') {
                $sku = is_string($post['preview_sku'] ?? null) ? $post['preview_sku'] : '';
                return $this->workspace->page($id, $input, $this->runner->preview($input, $sku));
            }
            if (!in_array($action, ['save', 'copy'], true)) {
                throw new LocalizedException(__('Unknown save operation.'));
            }
            if ($action === 'save' && $id && !empty($this->profiles->get($id)['definition']['review_required'])
                && (string)($input['review_required'] ?? '') !== '1'
                && !$this->_authorization->isAllowed('KramKit_ProductFeed::publish')) {
                throw new LocalizedException(__('Publication permission is required to disable manual approval.'));
            }
            if ($action === 'copy') {
                $input['interval'] = $input['interval_minutes'] = $input['after_import'] = 0;
                $input['schedule_times'] = $input['schedule_cron'] = '';
                $input['refresh_minutes'] = $input['condition_confirmed'] = 0;
            }
            $id = $this->profiles->save($input, $action === 'copy' ? 0 : $id, $revision);
            $this->messageManager->addSuccessMessage(__('The feed profile has been saved.'));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            try {
                if (!$id || (int)$this->profiles->get($id)['revision'] === $revision) {
                    return $this->workspace->page($id, $input);
                }
            } catch (LocalizedException) {
                return $this->resultRedirectFactory->create()->setPath('*/*/index');
            }
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', ['id' => $id]);
    }
}
