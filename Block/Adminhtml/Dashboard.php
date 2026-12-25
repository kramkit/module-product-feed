<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Block\Adminhtml;

use Magento\Backend\Block\Template;

class Dashboard extends Template
{
    public function setWorkspace(array $data): self
    {
        $this->setData('workspace', $data);
        return $this;
    }

    public function workspace(): array
    {
        return (array)$this->getData('workspace');
    }

    public function allowed(string $resource): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductFeed::' . $resource);
    }

    public function canViewOrders(): bool
    {
        return $this->_authorization->isAllowed('Magento_Sales::sales_order');
    }

    public function canEditProduct(): bool
    {
        return $this->_authorization->isAllowed('Magento_Catalog::products');
    }

    public function fieldLabel(string $field): string
    {
        return (string)match ($field) {
            'id' => __('Offer ID'),
            'title' => __('Title'),
            'description' => __('Description'),
            'link' => __('Product URL'),
            'image_link' => __('Image URL'),
            'price' => __('Price'),
            'sale_price' => __('Sale price'),
            'availability' => __('Availability'),
            'item_group_id' => __('Item group ID'),
            'condition' => __('Condition'),
            'brand' => __('Brand'),
            'gtin' => __('GTIN'),
            'mpn' => __('MPN'),
            'color' => __('Color'),
            'size' => __('Size'),
            'material' => __('Material'),
            'pattern' => __('Pattern'),
            'gender' => __('Gender'),
            'age_group' => __('Age group'),
            'google_product_category' => __('Google product category'),
            'product_type' => __('Product type'),
            'custom_label_0' => __('Custom label 0'),
            'custom_label_1' => __('Custom label 1'),
            'custom_label_2' => __('Custom label 2'),
            'custom_label_3' => __('Custom label 3'),
            'custom_label_4' => __('Custom label 4'),
            default => $field,
        };
    }

    public function statusLabel(string $status): string
    {
        return (string)match ($status) {
            'eligible' => __('Eligible'),
            'rejected' => __('Rejected'),
            'parent' => __('Parent'),
            'filtered' => __('Filtered'),
            'review' => __('Awaiting approval'),
            'declined' => __('Declined'),
            'unchanged' => __('Unchanged'),
            'refresh' => __('Inventory refresh'),
            'published' => __('Published'),
            'blocked' => __('Blocked'),
            'audited' => __('Audited'),
            'failed' => __('Failed'),
            'running' => __('Running'),
            'stopped' => __('Stopped'),
            'audit' => __('Audit'),
            'generate' => __('Generate'),
            'error' => __('Error'),
            'warning' => __('Warning'),
            'info' => __('Information'),
            default => $status,
        };
    }
}
