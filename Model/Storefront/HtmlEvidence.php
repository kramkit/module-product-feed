<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

final class HtmlEvidence
{
    public function __construct(
        private readonly StructuredData $structuredData,
        private readonly ConfigurableData $configurableData
    ) {
    }

    public function inspect(string $html, string $sku, bool $variant, array $robots, string $link = ''): array
    {
        $document = new DOMDocument();
        if ($html === '' || !$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('The evidence does not contain readable HTML.');
        }
        $xpath = new DOMXPath($document);
        $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $lower = 'abcdefghijklmnopqrstuvwxyz';
        foreach ($xpath->query('//head/meta[@name]') as $meta) {
            if ($meta instanceof DOMElement
                && in_array(strtolower($meta->getAttribute('name')), ['robots', 'googlebot', 'bingbot'], true)) {
                $robots[] = $meta->getAttribute('content');
            }
        }
        $canonical = [];
        foreach ($xpath->query("//head/link[contains(concat(' ',normalize-space(translate(@rel,'$upper','$lower')),' '),' canonical ')]") as $canonicalLink) {
            if ($canonicalLink instanceof DOMElement) {
                $canonical[] = substr(trim($canonicalLink->getAttribute('href')), 0, 4096);
            }
        }
        $selected = $this->values($xpath, '//*[@data-selected-sku or @data-variant-sku][not(self::option)]', 'data-selected-sku');
        $productSkus = $this->values(
            $xpath,
            "//*[contains(concat(' ',normalize-space(@class),' '),' product-info-main ')]//*[contains(concat(' ',normalize-space(@class),' '),' sku ')]/*[contains(concat(' ',normalize-space(@class),' '),' value ')]",
            'content'
        );
        $prices = $this->values(
            $xpath,
            "//*[@data-price-type='finalPrice' and @data-price-amount and not(ancestor::*[contains(concat(' ',normalize-space(@class),' '),' related ') or contains(concat(' ',normalize-space(@class),' '),' upsell ')])]",
            'data-price-amount'
        );
        $currencies = $this->values($xpath, "//head/meta[@property='product:price:currency']", 'content');
        $stock = [];
        foreach ($xpath->query("//*[contains(concat(' ',normalize-space(@class),' '),' stock ')]") as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $classes = preg_split('/\s+/', trim($node->getAttribute('class')));
            if (!$this->hidden($node)) {
                if (in_array('available', $classes, true)) {
                    $stock[] = 'in_stock';
                } elseif (in_array('unavailable', $classes, true)) {
                    $stock[] = 'out_of_stock';
                }
            }
        }
        return [
            'canonical' => array_values(array_unique($canonical)),
            'noindex' => preg_match('/\b(?:noindex|none)\b/i', implode(',', $robots)) === 1,
            'selected_skus' => $selected,
            'page_skus' => $productSkus,
            'js_selection_hint' => preg_match('~Magento_ConfigurableProduct/js/configurable|Magento_Swatches/js/swatch-renderer|"spConfig"|"jsonConfig"~i', $html) === 1,
            'price' => $prices,
            'currency' => $currencies,
            'availability' => array_values(array_unique($stock)),
            'json_ld' => $this->structuredData->inspect($xpath, $sku, $variant),
            'configurable' => $variant ? $this->configurableData->inspect($xpath, $sku, $link) : [],
        ];
    }

    private function values(DOMXPath $xpath, string $query, string $attribute): array
    {
        $values = [];
        foreach ($xpath->query($query) as $node) {
            if (!$node instanceof DOMElement || $this->hidden($node)) {
                continue;
            }
            $value = $node->getAttribute($attribute);
            if ($value === '' && $attribute === 'data-selected-sku') {
                $value = $node->getAttribute('data-variant-sku');
            } elseif ($value === '') {
                $value = $node->textContent;
            }
            $value = substr(trim($value), 0, 512);
            if ($value !== '') {
                $values[$value] = $value;
            }
        }
        return array_values($values);
    }

    private function hidden(DOMElement $node): bool
    {
        for ($parent = $node; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if ($parent->hasAttribute('hidden') || strtolower($parent->getAttribute('aria-hidden')) === 'true'
                || preg_match('/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\b/i', $parent->getAttribute('style'))
                || preg_match('/(?:^|\s)(?:no-display|old-price)(?:\s|$)/', $parent->getAttribute('class'))) {
                return true;
            }
        }
        return false;
    }
}
