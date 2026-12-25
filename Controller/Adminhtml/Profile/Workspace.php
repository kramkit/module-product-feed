<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Controller\Adminhtml\Profile;

use KramKit\ProductFeed\Model\Catalog\Reader;
use KramKit\ProductFeed\Model\Definition;
use KramKit\ProductFeed\Model\Diagnostics\Doctor;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Service;
use Magento\Framework\Exception\LocalizedException;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Workspace
{
    public function __construct(
        private readonly PageFactory $pages,
        private readonly Profiles $profiles,
        private readonly Reader $reader,
        private readonly Service $remote,
        private readonly Definition $definition,
        private readonly Doctor $diagnostics,
        private readonly \KramKit\ProductFeed\Model\Attribution\Report $attribution,
        private readonly \KramKit\ProductFeed\Model\Listing\Workflow $listings,
        private readonly \KramKit\ProductFeed\Model\Insights\Report $insightReport,
        private readonly \KramKit\ProductFeed\Model\Publication\Control $control,
        private readonly \KramKit\ProductFeed\Model\Optimization\Store $jobs,
        private readonly \KramKit\ProductFeed\Model\Optimization\Workflow $optimization
    ) {
    }

    public function page(int $id, ?array $draft = null, ?array $preview = null, ?string $url = null): Page
    {
        $stores = $this->profiles->options();
        $attributes = $this->reader->attributeOptions();
        $profile = $id ? $this->profiles->get($id) : [
            'id' => 0, 'revision' => 0,
            'definition' => $this->definition->defaults((int)array_key_first($stores), $attributes),
        ];
        $profile['definition'] = array_replace_recursive(
            $this->definition->defaults((int)array_key_first($stores), $attributes),
            $profile['definition']
        );
        $saved = $profile['definition'];
        if ($draft !== null) {
            foreach ($profile['definition'] as $key => $value) {
                if ($key === 'mapping') {
                    foreach ($value as $field => $default) {
                        if (is_string($draft['mapping'][$field] ?? null)) {
                            $profile['definition']['mapping'][$field] = $draft['mapping'][$field];
                        }
                    }
                } elseif (is_scalar($draft[$key] ?? null)) {
                    $profile['definition'][$key] = $draft[$key];
                }
            }
        }
        $profiles = $this->profiles->all();
        $runs = $id ? $this->profiles->history($id) : [];
        /** @var Page $page */
        $page = $this->pages->create();
        $page->addHandle('kramkitfeed_profile_index');
        $page->setActiveMenu('KramKit_ProductFeed::view');
        $page->getConfig()->getTitle()->prepend(__('Product Feeds and Catalog Audit'));
        $dashboard = $page->getLayout()->getBlock('kramkit.feed.dashboard');
        if (!$dashboard instanceof \KramKit\ProductFeed\Block\Adminhtml\Dashboard) {
            throw new \RuntimeException((string)__('The product feed dashboard layout could not be loaded.'));
        }
        $versions = $id ? $this->profiles->versions($id) : [];
        $diagnostics = null;
        if ($dashboard->allowed('publish')) {
            try {
                $diagnostics = $this->diagnostics->run(null, false, false);
            } catch (\Throwable) {
                $diagnostics = ['status' => 'error'];
            }
        }
        $progress = $id ? $this->control->progress($id) : null;
        $insights = null;
        if ($dashboard->allowed('publish') && $dashboard->allowed('manage')) {
            try {
                $insights = $this->insightReport->run($id ?: null);
            } catch (\Throwable) {
                $insights = false;
            }
        }
        $review = null;
        if ($id && $dashboard->allowed('publish') && $dashboard->allowed('manage')) {
            $recent = array_map('intval', $this->jobs->recent($id));
            $job = (int)$dashboard->getRequest()->getParam('copy_job');
            if (!in_array($job, $recent, true)) {
                $job = 0;
            }
            $review = ['recent' => $recent, 'selected' => $job];
            if ($job) {
                $after = max(0, (int)$dashboard->getRequest()->getParam('after'));
                $rows = $this->jobs->page($job, $after, 21);
                $review += [
                    'status' => $this->optimization->status($job),
                    'rows' => array_slice($rows, 0, 20),
                    'next' => count($rows) > 20 ? (int)$rows[19]['id'] : null,
                ];
            }
        }
        $performance = null;
        if ($id && !empty($saved['attribution_enabled']) && $dashboard->allowed('publish')
            && $dashboard->allowed('manage')) {
            try {
                $performance = $this->attribution->run($id, gmdate('Y-m-d', time() - 29 * 86400), gmdate('Y-m-d'));
            } catch (\Throwable) {
                $performance = false;
            }
        }
        $sellerAccounts = [];
        if ($id && $dashboard->allowed('listings') && $dashboard->allowed('publish') && $dashboard->allowed('manage')
            && str_ends_with($saved['channel'], '_listing')) {
            try {
                $sellerAccounts = $this->listings->dashboard($id, $saved['channel']);
            } catch (\Throwable) {
                $sellerAccounts = [];
            }
        }
        $connections = [];
        $remoteError = '';
        if ($id && $dashboard->allowed('publish')) {
            try {
                foreach ($this->remote->connections($id) as $item) {
                    $connections[] = $this->remote->status($id, $item['name']);
                }
            } catch (LocalizedException $error) {
                $remoteError = $error->getMessage();
            }
        }
        $data = compact('profiles', 'stores', 'attributes', 'profile', 'runs', 'preview', 'url',
            'versions', 'connections', 'remoteError', 'saved', 'diagnostics', 'performance', 'sellerAccounts', 'insights', 'progress', 'review');
        $dashboard->setWorkspace($data);
        $builder = $dashboard->getChildBlock('builder');
        if (!$builder instanceof \KramKit\ProductFeed\Block\Adminhtml\Builder) {
            throw new \RuntimeException((string)__('The product feed editor could not be loaded.'));
        }
        $builder->setWorkspace($data);
        return $page;
    }
}
