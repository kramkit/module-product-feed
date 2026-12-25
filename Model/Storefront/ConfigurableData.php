<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use DOMElement;
use DOMXPath;
use JsonException;

final class ConfigurableData
{
    public function inspect(DOMXPath $xpath, string $sku, string $link): array
    {
        $fragment = (string)parse_url($link, PHP_URL_FRAGMENT);
        $options = [];
        if (preg_match('/\A\d+=\d+(?:&\d+=\d+)*\z/', $fragment)) {
            parse_str($fragment, $options);
        }
        $matches = [];
        foreach ($xpath->query('//script[@type="text/x-magento-init"] | //*[@data-mage-init]') as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }
            $value = $element->hasAttribute('data-mage-init') ? $element->getAttribute('data-mage-init') : $element->textContent;
            try {
                $config = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            $this->collect($config, $sku, $options, $matches);
        }
        return array_values(array_unique($matches, SORT_REGULAR));
    }

    private function collect(mixed $node, string $sku, array $options, array &$matches): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $component => $settings) {
            if (is_array($settings) && in_array($component, [
                'configurable', 'Magento_ConfigurableProduct/js/configurable',
                'SwatchRenderer', 'Magento_Swatches/js/swatch-renderer',
            ], true)) {
                $config = $settings['spConfig'] ?? $settings['jsonConfig'] ?? [];
                if (is_array($config)) {
                    $this->variants($config, $sku, $options, $matches);
                }
            }
            if (is_array($settings)) {
                $this->collect($settings, $sku, $options, $matches);
            }
        }
    }

    private function variants(array $config, string $sku, array $options, array &$matches): void
    {
        foreach ((array)($config['optionPrices'] ?? []) as $id => $prices) {
            $knownSku = $config['sku'][$id] ?? null;
            $index = $config['index'][$id] ?? [];
            $sameOptions = $options !== [] && is_array($index) && $index == $options;
            if ($knownSku === $sku || ($knownSku === null && $sameOptions)) {
                $amount = $prices['finalPrice']['amount'] ?? null;
                $matches[] = [
                    'identity' => $knownSku === $sku ? 'sku' : 'offer_url_options',
                    'link_options_match' => $options === [] || !$index ? null : $sameOptions,
                    'price' => is_numeric($amount) ? (string)$amount : null,
                ];
            } elseif ($sameOptions && is_string($knownSku)) {
                $matches[] = ['identity' => 'different_sku', 'link_options_match' => false, 'price' => null];
            }
        }
    }
}
