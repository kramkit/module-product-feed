<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Refresh;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Catalog\Offer;
use KramKit\ProductFeed\Model\Catalog\Reader as Catalog;
use KramKit\ProductFeed\Model\Catalog\Relations;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mview\View\StateInterface;
use Magento\Indexer\Model\IndexerFactory;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Reader
{
    private const BATCH_SIZE = 200;
    private const CHANNELS = [
        'google', 'google_apparel', 'google_unit_pricing', 'google_certification',
        'meta', 'meta_apparel', 'microsoft', 'microsoft_apparel', 'tiktok', 'tiktok_video', 'pinterest',
    ];
    private const DEPENDENT_FIELDS = [
        'availability_date', 'sale_price_effective_date', 'expiration_date', 'quantity',
        'unit_price', 'vat_rate', 'promotion_id',
    ];

    public function __construct(
        private readonly Artifacts $artifacts,
        private readonly Catalog $catalog,
        private readonly Offer $offer,
        private readonly Relations $relations,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly ProductFactory $products,
        private readonly IndexerFactory $indexers,
        private readonly DefaultStockProviderInterface $defaultStock,
    ) {
    }

    /** Accepts a validated profile definition. */
    public function supports(array $d): bool
    {
        $channel = $d['channel'] ?? '';
        $preset = \KramKit\ProductFeed\Model\Channel\Presets::all()[$channel] ?? [];
        if (isset($preset['base']) && !in_array('sale_price', $preset['required'], true)) {
            $channel = $preset['base'];
        }
        if (!in_array($channel, self::CHANNELS, true) || ($d['stock'] ?? '') !== 'all'
            || ($d['rules'] ?? '') !== '' || ($d['min_price'] ?? '') !== '' || ($d['max_price'] ?? '') !== ''
            || ($d['category_ids'] ?? '') !== '' || ($d['mapping']['availability'] ?? '') !== ''
        ) {
            return false;
        }
        $fields = Layout::resolve($d['channel'], $d['format'], $d['layout'])['fields'];
        if (!isset($fields['id'], $fields['availability'], $fields['price'], $fields['sale_price'], $fields['item_group_id'])) {
            return false;
        }
        foreach (self::DEPENDENT_FIELDS as $field) {
            if (isset($fields[$field]) && ($d['mapping'][$field] ?? '') !== '') {
                return false;
            }
        }
        return true;
    }

    /** Refresh only the identities present in a verified private snapshot. */
    public function rows(array $d, array $published): \Generator
    {
        if (!$this->supports($d)) {
            throw new LocalizedException(__('This profile requires a full generation.'));
        }
        /** @var Store $store */
        $store = $this->stores->getStore((int)$d['store_id']);
        if (!$store->getId() || !$store->getIsActive() || !$store->getWebsiteId()) {
            throw new LocalizedException(__('Select an active storefront store view to refresh offers.'));
        }
        $stockId = $this->catalog->stockId($store);
        if (!$stockId) {
            throw new LocalizedException(__('The selected website has no stock index.'));
        }
        $this->assertIndexes($stockId);
        $prices = $this->catalog->priceTable($store);
        $pricing = $this->offer->pricingContext($store);
        $priceProduct = $this->products->create();
        $path = $this->artifacts->path((int)$published['id'], 'offers.jsonl');
        $snapshot = fopen($path, 'rb');
        if ($snapshot === false) {
            throw new LocalizedException(__('The verified offer snapshot is unavailable.'));
        }
        $count = 0;
        $batch = [];
        $dependent = array_fill_keys(self::DEPENDENT_FIELDS, true);
        try {
            while (($line = fgets($snapshot)) !== false) {
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                $id = filter_var($row['_entity_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || isset($batch[$id]) || !is_string($row['id'] ?? null) || $row['id'] === ''
                    || !in_array($row['availability'] ?? '', ['in_stock', 'out_of_stock'], true)
                    || array_intersect_key($row, $dependent) !== []
                ) {
                    throw new LocalizedException(__('The offer snapshot requires a full generation before refresh.'));
                }
                $batch[$id] = $row;
                ++$count;
                if (count($batch) === self::BATCH_SIZE) {
                    yield from $this->batch($batch, $store, $prices, $stockId, $priceProduct, $pricing, $d['channel']);
                    $batch = [];
                }
            }
            if (!feof($snapshot) || $count !== (int)$published['summary']['counts']['eligible']) {
                throw new LocalizedException(__('The verified offer snapshot could not be read completely.'));
            }
            if ($batch !== []) {
                yield from $this->batch($batch, $store, $prices, $stockId, $priceProduct, $pricing, $d['channel']);
            }
            $this->assertIndexes($stockId);
        } finally {
            fclose($snapshot);
        }
    }

    private function assertIndexes(int $stockId): void
    {
        $stockIndex = $stockId === $this->defaultStock->getId() ? 'cataloginventory_stock' : 'inventory';
        foreach (['catalog_product_price', $stockIndex] as $name) {
            $indexer = $this->indexers->create()->load($name);
            $view = $indexer->getView();
            if (!$indexer->isValid() || ($indexer->isScheduled() && (
                $view->getState()->getStatus() !== StateInterface::STATUS_IDLE
                || $view->getChangelog()->getVersion() > (int)$view->getState()->getVersionId()
            ))) {
                throw new LocalizedException(__('Wait for the %1 index to finish before refreshing offers.', $name));
            }
        }
    }

    private function batch(
        array $batch,
        Store $store,
        string $prices,
        int $stockId,
        Product $priceProduct,
        array $pricing,
        string $channel
    ): \Generator {
        $connection = $this->resource->getConnection();
        // Let Magento add the effective, store-scoped visibility expression after selecting the static columns.
        $children = $this->catalog->products($store)->addAttributeToFilter('entity_id', ['in' => array_keys($batch)]);
        $children->getSelect()->reset(Select::COLUMNS)->columns(['entity_id', 'sku', 'type_id', 'required_options'], 'e');
        $children->addAttributeToSelect('visibility', 'left');
        $select = $children->getSelect()->joinLeft(
            ['feed_price' => $prices],
            'feed_price.entity_id = e.entity_id AND feed_price.customer_group_id = ' . GroupInterface::NOT_LOGGED_IN_ID
                . ' AND feed_price.website_id = ' . (int)$store->getWebsiteId(),
            ['feed_regular_price' => 'price', 'feed_final_price' => 'final_price', 'feed_tax_class_id' => 'tax_class_id']
        );
        $products = $connection->fetchAssoc($select);
        $parents = $this->catalog->products($store)
            ->addAttributeToFilter('type_id', Configurable::TYPE_CODE)
            ->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $links = $this->relations->parents(
            $parents,
            array_keys(array_filter($products, static fn(array $p): bool => in_array(
                $p['type_id'], [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL], true
            )))
        );
        $parentIds = array_unique(array_filter(array_column($links, 'parent_id')));
        $parentSkus = $parentIds === [] ? [] : $connection->fetchPairs(
            (clone $parents->getSelect())->reset(Select::COLUMNS)
                ->columns(['entity_id', 'sku'], 'e')->where('e.entity_id IN (?)', $parentIds)
        );
        $eligible = [];
        foreach ($batch as $id => $row) {
            $product = $products[$id] ?? null;
            $parentSku = $parentSkus[$links[$id]['parent_id'] ?? 0] ?? '';
            $visible = isset($product['visibility'])
                && (int)$product['visibility'] !== Visibility::VISIBILITY_NOT_VISIBLE;
            if ($product === null || $product['sku'] !== $row['id']
                || !in_array($product['type_id'], [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL, 'downloadable'], true)
                || $parentSku !== ($row['item_group_id'] ?? '') || (!$visible && $parentSku === '')
                || ($parentSku !== '' && (int)$product['required_options'] !== 0)
            ) {
                yield $id => [
                    'entity_id' => $id, 'sku' => $row['id'], 'status' => 'filtered', 'row' => [],
                    'issues' => [Relations::issue(
                        'info',
                        'refresh_offer_unavailable',
                        'scope',
                        (string)__('The original offer is disabled, removed or no longer eligible in this storefront.')
                    )],
                ];
                continue;
            }
            $eligible[$id] = $row;
        }
        $stock = $this->catalog->salability($stockId, array_column($eligible, 'id'));
        foreach ($eligible as $id => $row) {
            $priceProduct->setData($products[$id] + ['store_id' => (int)$store->getId()]);
            [$row['price'], $sale] = $this->offer->prices($priceProduct, $pricing);
            unset($row['sale_price']);
            if ($sale !== '') {
                $row['sale_price'] = $sale;
            }
            $sku = $row['id'];
            if (!isset($stock[$sku]) || !is_numeric($products[$id]['feed_tax_class_id'])) {
                throw new LocalizedException(__('The storefront price or stock index is incomplete for offer %1.', $sku));
            }
            $row['availability'] = $stock[$sku] ? 'in_stock' : 'out_of_stock';
            if (Fields::invalidReason('price', $channel, $row) !== null
                || ($sale !== '' && Fields::invalidReason('sale_price', $channel, $row) !== null)
            ) {
                throw new LocalizedException(__('The indexed price is invalid for offer %1.', $sku));
            }
            yield $id => ['entity_id' => $id, 'sku' => $sku, 'status' => 'eligible', 'row' => $row, 'issues' => []];
        }
    }
}
