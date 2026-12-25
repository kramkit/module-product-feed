<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

class Inspection
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules,
        private readonly Product $product,
        private readonly PublicFetch $fetcher,
        private readonly LocalEvidence $local,
        private readonly HtmlEvidence $html,
        private readonly Parity $parity
    ) {
    }

    public function run(int $id, string $sku, int $limit, bool $fetch, ?string $html, ?string $image, ?string $tracking): array
    {
        [$profile, $run, $rows] = $this->profiles->locked($id, function (array $profile) use ($id, $sku, $limit): array {
            $publicationId = (int)$profile['published_id'];
            if ($publicationId < 1) {
                throw new RuntimeException('Publish this profile before inspecting its storefront evidence.');
            }
            $run = $this->profiles->run($publicationId);
            if ((int)$run['profile_id'] !== $id || (int)($run['summary']['store_id'] ?? 0) !== $profile['definition']['store_id']
                || !$this->artifacts->intact($run)) {
                throw new RuntimeException('The current publication could not be verified.');
            }
            return [$profile, $run, $this->offers($publicationId, $sku, $limit)];
        });
        $storeId = $profile['definition']['store_id'];
        /** @var Store $store */
        $store = $this->stores->getStore($storeId);
        if (!$store->getIsActive()) {
            throw new RuntimeException('The published profile store view is inactive.');
        }
        $pages = [];
        $media = [];
        if ($fetch) {
            $pages = [$store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true), $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true)];
            $media = [...$pages, $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, true)];
        }
        $htmlBytes = $html !== null ? $this->local->read($html, PublicFetch::HTML_LIMIT) : null;
        $imageBytes = $image !== null ? $this->local->read($image, PublicFetch::IMAGE_LIMIT) : null;
        $items = [];
        $counts = ['pass' => 0, 'mismatch' => 0, 'unverified' => 0];
        foreach ($rows as $offer) {
            $checks = [];
            $page = $imageEvidence = null;
            if ($fetch || $htmlBytes !== null) {
                try {
                    $response = $fetch
                        ? $this->fetcher->get($offer['link'] ?? '', $pages, PublicFetch::HTML_LIMIT)
                        : ['status' => null, 'type' => 'text/html', 'robots' => [], 'body' => $htmlBytes];
                    $checks['landing_page'] = $this->response($response, '~^\s*(?:text/html|application/xhtml\+xml)(?:\s*;|\s*$)~i');
                    if ($checks['landing_page']['status'] === 'pass') {
                        $page = $this->html->inspect(
                            $response['body'],
                            $offer['id'],
                            !empty($offer['item_group_id']),
                            $response['robots'],
                            $offer['link'] ?? ''
                        );
                    }
                } catch (RuntimeException $error) {
                    $checks['landing_page'] = ['status' => 'unverified', 'reason' => $error->getMessage()];
                }
            }
            if ($fetch || $imageBytes !== null) {
                try {
                    $response = $fetch
                        ? $this->fetcher->get($offer['image_link'] ?? '', $media, PublicFetch::IMAGE_LIMIT)
                        : ['status' => null, 'type' => 'image/unknown', 'body' => $imageBytes];
                    $imageEvidence = $this->response($response, '~^\s*image/~i');
                    if ($imageEvidence['status'] === 'pass') {
                        $imageEvidence = $this->parity->image($response['body']) + $imageEvidence;
                    }
                } catch (RuntimeException $error) {
                    $imageEvidence = ['status' => 'unverified', 'reason' => $error->getMessage()];
                }
            }
            [$trackingId, $source] = $this->tracking($storeId, $offer, $tracking);
            $checks += $this->parity->compare($offer, $page, $imageEvidence, $trackingId);
            $checks['tracking_id']['source'] = $source;
            foreach ($checks as $check) {
                ++$counts[$check['status']];
            }
            $items[] = ['id' => $offer['id'], 'item_group_id' => $offer['item_group_id'] ?? null, 'checks' => $checks];
        }
        return [
            'profile_id' => $id,
            'published_run_id' => (int)$run['id'],
            'store_id' => $storeId,
            'store_code' => $store->getCode(),
            'evidence' => $fetch ? 'public_https' : ($htmlBytes !== null || $imageBytes !== null ? 'local_files' : 'publication_only'),
            'status' => $counts['mismatch'] ? 'mismatch' : ($counts['unverified'] ? 'incomplete' : 'pass'),
            'counts' => $counts,
            'items' => $items,
        ];
    }

    private function offers(int $run, string $sku, int $limit): array
    {
        $file = @fopen($this->artifacts->path($run, 'offers.jsonl'), 'rb');
        if (!$file) {
            throw new RuntimeException('Could not open the verified publication snapshot.');
        }
        $rows = [];
        try {
            while (count($rows) < $limit && ($line = fgets($file, 262145)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    throw new RuntimeException('A published offer exceeds the row limit or is truncated.');
                }
                $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                if ($sku === '' || $sku === $row['id']) {
                    $rows[] = $row;
                }
            }
        } finally {
            fclose($file);
        }
        if ($rows === []) {
            throw new RuntimeException('No matching offer was found in the current publication.');
        }
        return $rows;
    }

    private function response(array $response, string $type): array
    {
        return [
            'status' => ($response['status'] === null || $response['status'] === 200)
                && preg_match($type, $response['type'] ?? '') === 1 ? 'pass' : 'mismatch',
            'http_status' => $response['status'],
            'content_type' => $response['status'] === null ? null : substr((string)$response['type'], 0, 128),
        ];
    }

    private function tracking(int $storeId, array $offer, ?string $observed): array
    {
        if ($observed !== null) {
            return [$observed, 'observed'];
        }
        if (!$this->modules->isEnabled('KramKit_GoogleAnalytics')) {
            return [null, 'unavailable'];
        }
        $variant = $this->config->getValue('kramkit_ga/catalog/variant', ScopeInterface::SCOPE_STORE, $storeId);
        $mode = $this->config->getValue('kramkit_ga/catalog/id', ScopeInterface::SCOPE_STORE, $storeId);
        $sku = $variant !== 'child' && !empty($offer['item_group_id']) ? $offer['item_group_id'] : $offer['id'];
        if ($mode !== 'id') {
            $sku = html_entity_decode(strip_tags($sku), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $sku = preg_replace('/[\p{C}\s]+/u', ' ', $sku) ?? '';
            return [mb_substr(trim($sku), 0, 100), 'configured'];
        }
        $id = $this->product->getIdBySku($sku);
        return [$id ? (string)$id : null, 'configured'];
    }
}
