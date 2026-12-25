<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Promotions\Source;
use KramKit\ProductFeed\Model\Promotions\Workflow;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\Rule;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php') || !isset($argv[1])) {
    exit("Run from a disposable Magento root with a storefront code.\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$store = $argv[1];
$workflow = $om->get(Workflow::class);
$scope = $om->get(Source::class)->scope($store, 'shopping_ads');
$resource = $om->get(RuleResource::class);
$db = $resource->getConnection();
if ($db !== $om->get(ResourceConnection::class)->getConnection()) {
    throw new RuntimeException('The test requires one database connection.');
}
$dir = sys_get_temp_dir() . '/review-' . bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create a private test directory.');
}
$file = $dir . '/sample.tsv';
try {
    $db->beginTransaction();
    try {
        $rule = $om->create(Rule::class);
        $rule->addData([
            'name' => 'Public discount test ' . bin2hex(random_bytes(8)),
            'is_active' => 1, 'website_ids' => [$scope['website_id']], 'customer_group_ids' => $scope['public_group_ids'],
            'coupon_type' => Rule::COUPON_TYPE_NO_COUPON, 'simple_action' => 'by_percent',
            'discount_amount' => 20, 'apply_to_shipping' => 0, 'simple_free_shipping' => 0,
            'from_date' => gmdate('Y-m-d'), 'to_date' => gmdate('Y-m-d', time() + 86400 * 7),
            'store_labels' => [$scope['store_id'] => 'Save 20% on all products'],
        ]);
        $rule->getConditions();
        $rule->getActions();
        $resource->save($rule);
        $id = (int)$rule->getId();
        $entry = $workflow->preview($store, 'shopping_ads', [$id], 0)['rules'][0];
        if ($entry['status'] !== 'candidate' || !isset($entry['review'])) {
            throw new RuntimeException('Cart rule was skipped. ' . ($entry['reason'] ?? 'Unknown reason.'));
        }
        $summary = $workflow->export($store, 'shopping_ads', [$entry['review']], true, $file);
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $row = array_combine(explode("\t", $lines[0]), explode("\t", $lines[1]));
        if ($summary['count'] !== 1 || count($lines) !== 2 || $row['long_title'] !== 'Save 20% on all products'
            || $row['offer_type'] !== 'no_code' || $row['promotion_id'] !== $entry['row']['promotion_id']
            || (fileperms($file) & 0077) !== 0) {
            throw new RuntimeException('The private file differs from the reviewed offer.');
        }
        $rule->setIsActive(0);
        $resource->save($rule);
        try {
            $workflow->export($store, 'shopping_ads', [$entry['review']], true, $dir . '/stale.tsv');
            throw new RuntimeException('A stale promotion was accepted.');
        } catch (LocalizedException) {
            if (file_exists($dir . '/stale.tsv')) {
                throw new RuntimeException('A stale file was written.');
            }
        }
    } finally {
        $db->rollBack();
    }
    $removed = $om->create(Rule::class);
    $resource->load($removed, $id);
    if ($removed->getId()) {
        throw new RuntimeException('Test rule was not rolled back.');
    }
} finally {
    foreach (glob($dir . '/*.tsv') as $path) {
        unlink($path);
    }
    rmdir($dir);
}
if (is_dir($dir)) {
    throw new RuntimeException('The export directory still exists.');
}
echo "Promotion preview, private export, stale review rejection and rollback passed.\n";
