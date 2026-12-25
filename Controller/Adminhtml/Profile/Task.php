<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Task extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::view';

    public function __construct(
        Action\Context $context,
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly Workspace $workspace,
        private readonly \KramKit\ProductFeed\Model\Publication\Control $control
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $permission = match ($request->getPostValue('action')) {
            'audit', 'generate', 'stop' => 'run',
            'rotate', 'revoke', 'rollback', 'approve', 'decline' => 'publish',
            'restore' => 'manage',
            'delete' => 'delete',
            default => null,
        };
        return $permission && parent::_isAllowed()
            && ($request->getPostValue('action') !== 'stop' || $this->_authorization->isAllowed('KramKit_ProductFeed::manage'))
            && $this->_authorization->isAllowed('KramKit_ProductFeed::' . $permission);
    }

    private function protectApproval(int $id): void
    {
        if (!empty($this->profiles->get($id)['definition']['review_required'])
            && !$this->_authorization->isAllowed('KramKit_ProductFeed::publish')) {
            throw new LocalizedException(__('Publication permission is required to restore a reviewed profile.'));
        }
    }

    public function execute()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $post = $request->getPostValue();
        $id = (int)($post['id'] ?? 0);
        $action = $post['action'];
        try {
            if (in_array($action, ['delete', 'rotate', 'restore', 'rollback', 'approve', 'decline', 'stop'], true) && ($post['confirm'] ?? '') !== '1') {
                throw new LocalizedException(__('Confirm the requested operation first.'));
            }
            $revision = (int)($post['revision'] ?? 0);
            $target = (int)($post['target'] ?? 0);
            $url = null;
            if ($action === 'stop') {
                if (!$this->control->stop($id, $target)) {
                    throw new LocalizedException(__('The selected run is no longer active.'));
                }
            } elseif ($action === 'approve' || $action === 'decline') {
                $this->runner->decide($id, $revision, $target, $action === 'approve');
            } elseif ($action === 'restore') {
                $this->protectApproval($id);
                $this->profiles->restore($id, $revision, $target);
            } elseif ($action === 'rollback') {
                $this->profiles->rollback($id, $revision, $target, (int)($post['current'] ?? 0));
            } else {
                $url = $this->profiles->task($id, $revision, $action);
            }
            if ($url) {
                /** @var \Magento\Framework\App\Response\Http $response */
                $response = $this->getResponse();
                $response->setHeader('Cache-Control', 'private, no-store', true);
                return $this->workspace->page($id, url: $url);
            }
            $this->messageManager->addSuccessMessage(match ($action) {
                'stop' => __('Stop requested for this run. The current publication stays available.'),
                'approve' => __('The verified feed is now published.'),
                'decline' => __('The candidate was declined. The active publication has not changed.'),
                'restore' => __('The settings were restored as a new revision. Review the schedule.'),
                'rollback' => __('The verified publication was restored. Save the profile to resume its schedule.'),
                'delete' => __('The profile and run history were deleted.'),
                'revoke' => __('The fetch URL was revoked.'),
                default => __('The operation is queued for Magento cron.'),
            });
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $action === 'delete' ? [] : ['id' => $id]);
    }
}
