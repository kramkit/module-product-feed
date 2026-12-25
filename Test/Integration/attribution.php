<?php

declare(strict_types=1);

use KramKit\ProductFeed\Model\Attribution\AttributeOrder;
use KramKit\ProductFeed\Model\Attribution\Config;
use KramKit\ProductFeed\Model\Attribution\Consent;
use KramKit\ProductFeed\Model\Attribution\Ledger;
use KramKit\ProductFeed\Model\Attribution\Links;
use KramKit\ProductFeed\Model\Attribution\Report;
use KramKit\ProductFeed\Model\Attribution\Visit;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Event;
use Magento\Framework\Event\ConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\Cookie\CookieMetadata;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\Cookie\SensitiveCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Order\ItemFactory as OrderItemFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !ctype_digit($argv[1]) || !is_file('app/bootstrap.php')) {
    exit("Run from a disposable Magento test root with an active store ID.\n");
}
require 'app/bootstrap.php';

$_SERVER['HTTPS'] = 'on';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$store = (int)$argv[1];
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore($store);
$request = $om->get(Http::class);
if (!$request->isSecure()) {
    throw new RuntimeException('The synthetic attribution request must be secure.');
}
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db !== $resource->getConnection('sales') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('This fixture requires an idle, single-connection Magento test database.');
}
$profiles = $om->get(Profiles::class);
$config = new Config(new DeploymentConfig($om->get(DeploymentConfig\Reader::class), [
    Config::ROOT => [
        'enabled' => true, 'signing_key' => bin2hex(random_bytes(32)),
        'stores' => [$store => ['consent_cookie' => 'fixture_marketing', 'consent_value' => 'granted']],
    ],
]));
$links = new Links($config, $stores);
$ledger = new Ledger($resource);
$jar = new class implements CookieManagerInterface {
    public array $cookies = [];

    public function getCookie($name, $default = null)
    {
        return $this->cookies[$name] ?? $default;
    }

    public function setSensitiveCookie($name, $value, ?SensitiveCookieMetadata $metadata = null)
    {
        throw new RuntimeException('Unexpected session cookie.');
    }

    public function setPublicCookie($name, $value, ?PublicCookieMetadata $metadata = null)
    {
        if ($metadata === null || !$metadata->getSecure() || !$metadata->getHttpOnly()
            || $metadata->getPath() !== '/' || $metadata->getSameSite() !== 'Lax') {
            throw new RuntimeException('The attribution cookie has insecure metadata.');
        }
        $this->cookies[$name] = $value;
    }

    public function deleteCookie($name, ?CookieMetadata $metadata = null)
    {
        unset($this->cookies[$name]);
    }
};
$consent = new Consent($config, $jar, $om->get(CookieMetadataFactory::class));
$visit = new Visit($config, $links, $consent, $ledger);
$attribute = new AttributeOrder(
    $config, $consent, $ledger, $visit, $request, $om->get(State::class), new NullLogger()
);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};

$db->beginTransaction();
try {
    $profile = $profiles->save([
        'name' => 'Attribution integration fixture ' . bin2hex(random_bytes(5)),
        'store_id' => $store, 'condition_confirmed' => 1, 'attribution_enabled' => 1, 'alerts' => 0,
    ]);
    $profiles->locked($profile, static function (array $definition) use ($profiles, $profile): void {
        [$run] = $profiles->begin($definition, 'generate');
        $profiles->finish($profile, $run, 'published', []);
    });
    $product = 2000000010;
    $otherProduct = $product + 1;
    $base = $links->storeOrigin($store);
    $check($base !== null, 'The fixture store requires a secure base URL.');
    $decorate = $links->forProfile($profile, $profiles->get($profile)['definition']);
    $check($decorate !== null, 'Opted-in profile has no landing decorator.');
    $tagged = $decorate($base . '/fixture-product?utm_source=feed#93=20', 'Fixture-Å-20', $product);
    parse_str((string)parse_url($tagged, PHP_URL_QUERY), $params);
    $token = $params[Links::PARAMETER] ?? '';
    $check($token !== '' && str_ends_with($tagged, '#93=20'), 'Landing URL lost its token or option selection.');
    $day = gmdate('Y-m-d');

    $visit->capture($store, $request, $token);
    $check($jar->cookies === [] && $ledger->clicks($profile, $store, $day, $day) === 0,
        'A click was recorded before consent.');
    $jar->cookies['fixture_marketing'] = 'granted';
    $damaged = ($token[0] === 'a' ? 'b' : 'a') . substr($token, 1);
    $visit->capture($store, $request, $damaged);
    $check($consent->visitor($store) === null, 'An invalid signature created a browser cookie.');
    $visit->capture($store, $request, $token);
    $visitor = $consent->visitor($store);
    $check($visitor !== null, 'Valid opt-in did not issue the attribution cookie.');
    $click = $ledger->latest($store, [$product], $visitor, time());
    $check($click !== null && (int)$click['profile_id'] === $profile, 'The signed click was not scoped to its profile.');
    $firstClick = strtotime($click['clicked_at'] . ' UTC');
    $ledger->record($profile, $store, $product, $visitor, $firstClick);
    $day = gmdate('Y-m-d', $firstClick);
    $check($ledger->clicks($profile, $store, $day, $day) === 1, 'A duplicate capture inflated the aggregate.');
    $check($ledger->latest($store, [$otherProduct], $visitor, time()) === null, 'An unrelated product matched the landing.');
    $check($ledger->latest($store, [$product], $visitor, time() + Config::WINDOW + 1) === null, 'An expired click matched.');

    $quote = $om->get(QuoteFactory::class)->create()->setStoreId($store);
    $order = $om->get(OrderFactory::class)->create()
        ->setStoreId($store)->setIncrementId('F' . bin2hex(random_bytes(8)))
        ->setState('processing')->setStatus('processing')->setBaseCurrencyCode('USD')->setOrderCurrencyCode('EUR')
        ->setIsVirtual(1)->setBaseGrandTotal(90)->setGrandTotal(90)->setSubtotal(100)->setBaseSubtotal(100);
    $order->setPayment($om->create(\Magento\Sales\Model\Order\Payment::class)->setMethod('checkmo'));
    $orderItemFactory = $om->get(OrderItemFactory::class);
    $orderParent = $orderItemFactory->create()->setProductId($product + 2)->setProductType('configurable')
        ->setName('Fixture configurable')->setSku('Fixture-configurable')->setQtyOrdered(5)
        ->setQtyCanceled(1)->setQtyRefunded(1)->setBaseRowTotal(100)->setBaseDiscountAmount(10)
        ->setBaseAmountRefunded(20)->setBaseDiscountRefunded(2);
    $orderChild = $orderItemFactory->create()->setProductId($product)->setProductType('simple')
        ->setName('Fixture variant')->setSku('Fixture-Å-20')->setQtyOrdered(5)->setBaseCost(7)->setParentItem($orderParent);
    $unrelated = $orderItemFactory->create()->setProductId($otherProduct)->setProductType('simple')
        ->setName('Unrelated fixture line')->setSku('Fixture-other')->setQtyOrdered(1)->setBaseRowTotal(999);
    $order->addItem($orderParent)->addItem($orderChild)->addItem($unrelated);
    $listeners = $om->get(ConfigInterface::class)->getObservers('sales_model_service_quote_submit_before');
    $check(in_array(AttributeOrder::class, array_column($listeners, 'instance'), true), 'No order observer registered.');
    $attribute->execute(new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])]));
    $check((int)$order->getData('kramkit_feed_product_id') === $product, 'The order event did not match the configurable child.');
    $om->get(OrderRepositoryInterface::class)->save($order);
    $check((int)$order->getEntityId() > 0, 'The attributed order was not saved.');

    $report = new Report($profiles, $ledger);
    $result = $report->run($profile, $day, $day, '12.00', 'USD');
    $sales = $result['by_base_currency']->USD;
    $check($result['deduplicated_clicks'] === 1 && $sales['orders'] === 1 && $sales['net_units'] === 3.0,
        'Unexpected click or attributed order totals.');
    $check($sales['net_merchandise_revenue'] === 54.0 && $sales['merchandise_cost'] === 21.0,
        'Variant matching, refunds, cancellations or revenue isolation is wrong.');
    $check($sales['gross_profit'] === 33.0 && $sales['roas'] === 4.5 && $sales['profit_after_ad_spend'] === 21.0,
        'Gross profit, ad spend or ROAS is wrong.');
    $check(count((array)$result['by_base_currency']) === 1, 'Order display currency was used instead of base currency.');

    unset($jar->cookies['fixture_marketing']);
    $visit->capture($store, $request, '');
    $check($consent->visitor($store) === null && $ledger->latest($store, [$product], $visitor, time()) === null,
        'Withdrawing consent did not clear the browser lookup.');
    $check($ledger->clicks($profile, $store, $day, $day) === 1, 'Withdrawal altered the anonymous click aggregate.');
} finally {
    $db->rollBack();
}

fwrite(STDOUT, "Attribution integration checks passed: {$checks}\n");
