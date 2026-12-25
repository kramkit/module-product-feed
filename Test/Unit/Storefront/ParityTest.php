<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Storefront;

use KramKit\ProductFeed\Model\Storefront\ConfigurableData;
use KramKit\ProductFeed\Model\Storefront\HtmlEvidence;
use KramKit\ProductFeed\Model\Storefront\LocalEvidence;
use KramKit\ProductFeed\Model\Storefront\Parity;
use KramKit\ProductFeed\Model\Storefront\PublicFetch;
use KramKit\ProductFeed\Model\Storefront\StructuredData;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ParityTest extends TestCase
{
    public function testSelectedMultilingualSkuAndItsStructuredOffer(): void
    {
        $offer = [
            'id' => 'T-Shirt-Écru-日本',
            'link' => 'https://shop.example.com/tee.html?___store=fr#93=6',
            'item_group_id' => 'Tee',
            'price' => '29.50 EUR',
            'sale_price' => '24.99 EUR',
            'availability' => 'in_stock',
        ];
        $html = <<<'HTML'
<!doctype html>
<html><head>
<link rel="canonical" href="/tee.html"><meta property="product:price:currency" content="EUR">
<script type="application/ld+json">
{"@graph":[{"@type":"ProductGroup","hasVariant":[
    {"@type":"Product","sku":"T-Shirt-Écru-日本","offers":{"@id":"#ecru"}},
    {"@type":"Product","sku":"BLUE","offers":{"@type":"Offer","price":"34.99","priceCurrency":"EUR"}}
]},{"@type":"Offer","@id":"#ecru","price":"24.99","priceCurrency":"EUR","availability":{"@id":"https://schema.org/InStock"}}]}
</script>
</head><body data-selected-sku="T-Shirt-Écru-日本">
<div class="stock available">In stock</div>
<div class="old-price"><span data-price-type="finalPrice" data-price-amount="29.50"></span></div>
<span data-price-type="finalPrice" data-price-amount="24.990"></span>
<span hidden data-price-type="finalPrice" data-price-amount="34.99"></span>
</body></html>
HTML;
        $evidence = (new HtmlEvidence(new StructuredData(), new ConfigurableData()))->inspect($html, $offer['id'], true, []);
        $parity = new Parity();
        $image = $parity->image(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true));
        $checks = $parity->compare($offer, $evidence, $image, $offer['id']);
        foreach ($checks as $name => $check) {
            self::assertSame('pass', $check['status'], $name);
        }
        self::assertSame(['24.99'], $checks['guest_price']['observed']);
        self::assertSame(1, $checks['structured_data']['product_groups']);
        self::assertSame(1, $checks['image']['width']);
    }

    public function testConfigurablePriceRemainsDistinctFromTheGuestSelection(): void
    {
        $offer = ['id' => 'CHILD', 'item_group_id' => 'PARENT', 'link' => 'https://shop.example.com/shoes#12=3',
            'availability' => 'out_of_stock', 'price' => '17.00 USD'];
        $html = <<<'HTML'
<html><head><link rel="canonical" href="https://elsewhere.example.com/shoes"></head><body>
<script type="text/x-magento-init">{"#product_addtocart_form":{"configurable":{"spConfig":{
    "sku":{"42":"CHILD"},"index":{"42":{"12":"3"}},"optionPrices":{"42":{"finalPrice":{"amount":17}}}
}}}}</script>
<span data-price-type="finalPrice" data-price-amount="10.00"></span></body></html>
HTML;
        $parser = new HtmlEvidence(new StructuredData(), new ConfigurableData());
        $parity = new Parity();
        $evidence = $parser->inspect($html, $offer['id'], true, ['googlebot: noindex'], $offer['link']);
        $checks = $parity->compare($offer, $evidence, $parity->image('<html>error</html>'), 'PARENT');
        self::assertSame('pass', $checks['configurable_price']['status']);
        self::assertSame('pass', $checks['configurable_link_options']['status']);
        self::assertSame('unverified', $checks['guest_price']['status']);
        self::assertSame('client_side_selection_possible', $checks['variant_selection']['evidence']);
        self::assertSame('mismatch', $checks['indexability']['status']);
        self::assertSame('mismatch', $checks['canonical']['status']);
        self::assertSame('mismatch', $checks['image']['status']);
        self::assertSame('mismatch', $checks['tracking_id']['status']);
        $wrong = $parser->inspect($html, 'CHILD', true, [], 'https://shop.example.com/shoes#12=4');
        self::assertSame('mismatch', $parity->compare($offer, $wrong, null, null)['configurable_link_options']['status']);
    }

    public function testPublicRequestRejectsUnsafeHostsAndAddresses(): void
    {
        self::assertSame('shop.example.com', PublicFetch::host('https://Shop.Example.com:443/a#b'));
        foreach ([
            'http://shop.example.com/', 'https://shop.example.com:8443/', 'https://127.0.0.1/',
            'https://[::1]/', 'https://u:p@shop.example.com/', 'https://shop.example.com%2f@elsewhere.example.com/',
            'https://shop.example.com\\@elsewhere.example.com/', 'https://shop.local/', 'file:///etc/hosts',
        ] as $bad) {
            self::assertNull(PublicFetch::host($bad), $bad);
        }
        foreach ([
            '127.0.0.1', '192.168.0.1', '169.254.169.254', '168.63.129.16', '161.26.0.1', '100.64.1.1',
            '198.18.1.1', '224.1.1.1', '::1', '::ffff:8.8.8.8', '2002:0808:0808::', '64:ff9b::1', '3fff::1', 'ff02::1',
        ] as $bad) {
            self::assertFalse(PublicFetch::isPublicAddress($bad), $bad);
        }
        self::assertTrue(PublicFetch::isPublicAddress('8.8.8.8'));
        self::assertTrue(PublicFetch::isPublicAddress('2606:4700:4700::1111'));
    }

    public function testLocalEvidenceRejectsStreamWrappers(): void
    {
        $this->expectException(RuntimeException::class);
        (new LocalEvidence())->read('php://memory', 100);
    }
}
