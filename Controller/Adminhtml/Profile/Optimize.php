<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Optimization\Recommendations;
use KramKit\ProductFeed\Model\Optimization\Store;
use KramKit\ProductFeed\Model\Optimization\Workflow;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Optimize extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::manage';

    public function __construct(Action\Context $context, private readonly Workflow $workflow, private readonly Store $jobs)
    {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_ProductFeed::view')
            && $this->_authorization->isAllowed('KramKit_ProductFeed::publish');
    }

    public function execute()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $post = $request->getPostValue();
        $profile = (int)($post['id'] ?? 0);
        $job = (int)($post['copy_job'] ?? 0);
        $action = $post['decision'] ?? null;
        try {
            if (in_array($action, [Recommendations::TITLE, Recommendations::DESCRIPTION], true)) {
                $result = $this->workflow->enqueue($profile, $action, null, false);
                $job = $result['job_id'];
                $this->messageManager->addSuccessMessage($result['existing']
                    ? __('Opened the existing job for this publication.')
                    : __('Suggestions queued. Use the enabled cron worker or the optimization CLI to process this job.'));
            } else {
                $skus = $post['skus'] ?? [];
                if (!in_array($action, ['approve', 'reject'], true) || ($post['confirm'] ?? '') !== '1'
                    || !is_array($skus) || !$skus || count($skus) > 20 || count(array_filter($skus, 'is_string')) !== count($skus)
                    || (int)$this->jobs->get($job)['profile_id'] !== $profile) {
                    throw new LocalizedException(__('Select suggestions for this profile and confirm your decision.'));
                }
                $result = $this->workflow->decide($job, array_values($skus), $action === 'approve');
                $this->messageManager->addSuccessMessage($action === 'approve'
                    ? __('Approved %1 suggestions. Review the updated profile and generate a new feed.', $result['count'])
                    : __('Rejected %1 suggestions.', $result['count']));
            }
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', ['id' => $profile, 'copy_job' => $job]);
    }
}
