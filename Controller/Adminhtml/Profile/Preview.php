<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Builder\CategoryTree;
use KramKit\ProductFeed\Model\Priorities;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Runner;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;

class Preview extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductFeed::manage';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly Priorities $priorities,
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly \KramKit\ProductFeed\Model\Campaign\Report $campaign,
        private readonly CategoryTree $tree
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
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        try {
            if (isset($post['campaign_profile'])) {
                $id = filter_var($post['campaign_profile'], FILTER_VALIDATE_INT);
                $expected = filter_var($post['publication'] ?? 0, FILTER_VALIDATE_INT);
                if (!$id || !$expected || !is_string($post['metrics'] ?? null)) {
                    throw new LocalizedException(__('Choose a publication and supply valid CSV text.'));
                }
                return $result->setData(['ok' => true, 'report' => $this->campaign->fromEditor($id, $expected, $post['metrics'])]);
            }
            if (isset($post['priorities'])) {
                if (!$this->_authorization->isAllowed('Magento_Sales::sales_order')) {
                    throw new LocalizedException(__('Order access is required to see sales totals.'));
                }
                return $result->setData(['ok' => true, 'report' => $this->priorities->report((int)$post['priorities'])]);
            }
            if (isset($post['category_store_id'])) {
                $id = filter_var($post['category_store_id'], FILTER_VALIDATE_INT);
                if (!$id || !isset($this->profiles->options()[$id])) {
                    throw new LocalizedException(__('Select an active store view.'));
                }
                return $result->setData(['ok' => true, 'categories' => $this->tree->forStore($id)]);
            }
            $sku = is_string($post['preview_sku'] ?? null) ? $post['preview_sku'] : '';
            if (($post['compare_templates'] ?? '') === '1') {
                $comparison = $this->runner->compareTemplates((array)($post['definition'] ?? []), $sku);
                return $result->setData(['ok' => true, 'comparison' => $comparison]);
            }
            $preview = $this->runner->preview((array)($post['definition'] ?? []), $sku);
            return $result->setData(['ok' => true, 'preview' => $preview]);
        } catch (LocalizedException $e) {
            return $result->setData(['ok' => false, 'message' => $e->getMessage()]);
        }
    }
}
