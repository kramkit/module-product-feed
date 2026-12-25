<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\UrlInterface;
use Magento\MediaStorage\Helper\File\Storage\Database as DatabaseMedia;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Api\Data\QuoteDetailsInterfaceFactory;
use Magento\Tax\Api\Data\QuoteDetailsItemInterfaceFactory;
use Magento\Tax\Api\Data\TaxClassKeyInterface;
use Magento\Tax\Api\Data\TaxClassKeyInterfaceFactory;
use Magento\Tax\Api\TaxCalculationInterface;
use Magento\Tax\Model\Config as TaxConfig;

final class Offer
{
    public function __construct(
        private readonly TaxCalculationInterface $taxCalculation,
        private readonly TaxConfig $taxConfig,
        private readonly TaxClassKeyInterfaceFactory $taxClass,
        private readonly QuoteDetailsInterfaceFactory $quoteDetails,
        private readonly QuoteDetailsItemInterfaceFactory $quoteItem,
        private readonly Filesystem $filesystem,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly DatabaseMedia $databaseMedia,
        private readonly MediaConfig $mediaConfig,
        private readonly ?Rendition $rendition = null,
    ) {
    }

    /** @return array{string, float, bool, bool} */
    public function pricingContext(Store $store): array
    {
        $currency = (string) $store->getDefaultCurrencyCode();
        $rate = $currency === (string) $store->getBaseCurrencyCode()
            ? 1.0
            : (float) $store->getBaseCurrency()->getRate($currency);

        return [
            $currency,
            $rate,
            $this->taxConfig->priceIncludesTax($store),
            (int) $this->taxConfig->getPriceDisplayType($store) === TaxConfig::DISPLAY_TYPE_INCLUDING_TAX,
        ];
    }

    /**
     * @param array{string, float, bool, bool} $context
     * @return array{string, string}
     */
    public function prices(Product $product, array $context): array
    {
        [$currency, $rate, $inputIncludesTax, $displayIncludesTax] = $context;
        $regular = $product->getData('feed_regular_price');
        $final = $product->getData('feed_final_price');
        if (!is_numeric($regular) || !is_numeric($final) || $rate <= 0.0 || $currency === '') {
            return ['', ''];
        }

        $displayRegular = $this->displayAmount($product, (float) $regular, $inputIncludesTax, $displayIncludesTax);
        $final = (float) $final === (float) $regular
            ? $displayRegular
            : $this->displayAmount($product, (float) $final, $inputIncludesTax, $displayIncludesTax);
        $regular = round($displayRegular * $rate, 2);
        $final = round($final * $rate, 2);

        return [
            number_format($regular, 2, '.', '') . ' ' . $currency,
            $final < $regular ? number_format($final, 2, '.', '') . ' ' . $currency : '',
        ];
    }

    private function displayAmount(
        Product $product,
        float $price,
        bool $inputIncludesTax,
        bool $displayIncludesTax,
    ): float {
        if ($price === 0.0 || (!$inputIncludesTax && !$displayIncludesTax)) {
            return $price;
        }

        $taxClass = $this->taxClass->create()
            ->setType(TaxClassKeyInterface::TYPE_ID)
            ->setValue((int) $product->getData('feed_tax_class_id'));
        $item = $this->quoteItem->create()
            ->setCode('feed')
            ->setQuantity(1)
            ->setType('product')
            ->setTaxClassKey($taxClass)
            ->setIsTaxIncluded($inputIncludesTax)
            ->setUnitPrice($price);
        $tax = $this->taxCalculation->calculateTax(
            $this->quoteDetails->create()->setItems([$item]),
            (int) $product->getStoreId(),
            false,
        );
        $amount = $tax->getItems()['feed'];

        return (float) ($displayIncludesTax ? $amount->getPriceInclTax() : $amount->getPrice());
    }

    public function link(Store $store, int $id, string $requestPath, array $selections, bool $secure = false): string
    {
        $path = $requestPath === '' ? 'catalog/product/view/id/' . $id . '/' : $requestPath;
        $url = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $secure || $store->isFrontUrlSecure()) . ltrim($path, '/');
        if (!$store->isUseStoreInUrl()) {
            $url .= '?' . http_build_query([StoreManagerInterface::PARAM_NAME => $store->getCode()]);
        }
        if ($selections !== []) {
            $url .= '#' . http_build_query($selections);
        }

        return $url;
    }

    public function imageDirectory(Store $store, bool $secure = false): ?ReadInterface
    {
        if (
            $this->deploymentConfig->get('remote_storage/driver', 'file') !== 'file'
            || $this->databaseMedia->checkDbUsage()
        ) {
            return null;
        }

        $secure = $secure || $store->isFrontUrlSecure();
        if (
            parse_url($store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, $secure), PHP_URL_HOST)
            !== parse_url($store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $secure), PHP_URL_HOST)
        ) {
            return null;
        }

        return $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
    }

    public function image(Store $store, ?ReadInterface $directory, Product $product, bool $secure = false, int $maxEdge = 0): string
    {
        return $this->mediaUrl($store, $directory, (string)$product->getData('image'), $secure, $maxEdge);
    }

    public function gallery(Store $store, ?ReadInterface $directory, Product $product, string $main, int $limit, bool $secure = false, int $maxEdge = 0): array
    {
        $entries = $product->getData('media_gallery')['images'] ?? [];
        usort($entries, static fn(array $a, array $b) =>
            [(int)($a['position'] ?? 0), $a['value_id'] ?? 0] <=> [(int)($b['position'] ?? 0), $b['value_id'] ?? 0]);
        $images = [];
        foreach ($entries as $entry) {
            if (!empty($entry['disabled']) || ($entry['media_type'] ?? 'image') !== 'image') {
                continue;
            }
            $url = $this->mediaUrl($store, $directory, (string)($entry['file'] ?? ''), $secure, $maxEdge);
            if ($url !== '' && $url !== $main) {
                $images[$url] = true;
                if (count($images) >= $limit) {
                    break;
                }
            }
        }
        return array_keys($images);
    }

    private function mediaUrl(Store $store, ?ReadInterface $directory, string $file, bool $secure, int $maxEdge): string
    {
        $file = ltrim($file, '/');
        $segments = explode('/', $file);
        if (
            $file === '' || $file === 'no_selection' || str_contains($file, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $file) || array_intersect($segments, ['', '.', '..'])
        ) {
            return '';
        }

        $path = $this->mediaConfig->getBaseMediaPath() . '/' . $file;
        if ($directory !== null && !$directory->isFile($path)) {
            return '';
        }

        $base = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, $secure || $store->isFrontUrlSecure())
            . $this->mediaConfig->getBaseMediaUrlAddition() . '/';
        if ($maxEdge > 0) {
            if (!$this->rendition) {
                throw new \Magento\Framework\Exception\LocalizedException(__('The product image service is unavailable.'));
            }
            return $this->rendition->url($file, $base, $maxEdge);
        }
        return $base . implode('/', array_map('rawurlencode', $segments));
    }
}
