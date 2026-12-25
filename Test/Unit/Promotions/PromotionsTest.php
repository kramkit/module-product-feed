<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Promotions;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\ProductFeed\Console\Promotions;
use KramKit\ProductFeed\Model\Promotions\File;
use KramKit\ProductFeed\Model\Promotions\Mapper;
use KramKit\ProductFeed\Model\Promotions\Source;
use KramKit\ProductFeed\Model\Promotions\Workflow;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\SalesRule\Model\Rule\Condition\Address;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine as ProductCombine;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PromotionsTest extends TestCase
{
    public function testNativePercentDiscountUsesStoreDatesAndValue(): void
    {
        $scope = $this->scope();
        $date = new DateTimeImmutable('2026-03-06T12:00:00-05:00');
        $row = (new Mapper())->map($this->rule(), $scope, $date)['row'];
        self::assertSame([
            'promotion_id' => 'KKSTORE3RULE9', 'product_applicability' => 'all_products', 'offer_type' => 'no_code',
            'long_title' => '15% off your order', 'promotion_effective_dates' => '2026-03-07T00:00:00-05:00/2026-03-10T23:59:59-04:00',
            'redemption_channel' => 'online', 'promotion_destination' => 'shopping_ads', 'generic_redemption_code' => '',
            'coupon_value_type' => 'percent_off', 'percent_off' => '15', 'money_off_amount' => '', 'minimum_purchase_amount' => '',
        ], $row);
    }

    public function testFixedCartRuleMapsOnlyAnExactQualifyingSubtotal(): void
    {
        $fixed = [
            'simple_action' => 'cart_fixed', 'discount_amount' => '10.5000', 'store_label' => '10.50 USD off orders of 50 USD or more',
            'conditions_serialized' => $this->tree(Combine::class, [$this->subtotal('50.0000')]),
        ] + $this->rule();
        $date = new DateTimeImmutable('2026-03-08');
        $mapper = new Mapper();
        $row = $mapper->map($fixed, $this->scope(), $date)['row'];
        self::assertSame('money_off', $row['coupon_value_type']);
        self::assertSame('10.50 USD', $row['money_off_amount']);
        self::assertSame('50.00 USD', $row['minimum_purchase_amount']);
        self::assertSame('', $row['percent_off']);
        self::assertSame('unsupported_checkout_currency', $mapper->map($fixed, ['single_currency' => false] + $this->scope(), $date)['reason']);
        unset($fixed['conditions_serialized']);
        self::assertSame('unsupported_fixed_amount_or_subtotal', $mapper->map($fixed + $this->rule(), $this->scope(), $date)['reason']);
    }

    public function testUnsupportedRulesReportConservativeReasons(): void
    {
        $mapper = new Mapper();
        $now = new DateTimeImmutable('2026-03-08');
        $segment = ['type' => 'Magento\\CustomerSegment\\Model\\Segment\\Condition\\Segment'];
        $cases = [
            [['website_ids' => [99]], 'outside_website'],
            [['is_active' => 0], 'inactive'],
            [['to_date' => '2026-11-30'], 'invalid_or_expired_dates'],
            [['from_date' => null], 'invalid_or_expired_dates'],
            [['customer_group_ids' => [1, 2]], 'restricted_customer_groups'],
            [['customer_group_ids' => [0, 1]], 'restricted_customer_groups'],
            [['conditions_serialized' => $this->tree(Combine::class, [$segment])], 'customer_segment'],
            [['conditions_serialized' => $this->tree('Vendor\\Custom\\Combine')], 'unsupported_rule_tree'],
            [['conditions_serialized' => '{'], 'unsupported_rule_tree'],
            [['conditions_serialized' => $this->tree(Combine::class, [$this->subtotal('10') + ['conditions' => []]])], 'complex_cart_conditions'],
            [['conditions_serialized' => $this->tree(Combine::class, [['operator' => '>'] + $this->subtotal('10')])], 'complex_cart_conditions'],
            [['actions_serialized' => $this->tree(ProductCombine::class, [['attribute' => 'sku']])], 'product_restrictions'],
            [['simple_free_shipping' => 1], 'shipping_or_quantity_restrictions'],
            [['discount_qty' => '2.0000'], 'shipping_or_quantity_restrictions'],
            [['simple_action' => 'by_fixed'], 'unsupported_discount_action'],
            [['simple_action' => 'buy_x_get_y'], 'unsupported_discount_action'],
            [['discount_amount' => '15.5000'], 'unsupported_percentage_amount'],
            [['discount_amount' => '100.0000'], 'unsupported_percentage_amount'],
            [['uses_per_customer' => 1], 'unsupported_or_limited_coupon'],
            [['coupon_type' => 3, 'use_auto_generation' => 1], 'unsupported_or_limited_coupon'],
            [['coupon_type' => 2, 'coupon' => ['type' => 1] + $this->coupon()], 'unsupported_or_limited_coupon'],
            [['coupon_type' => 2, 'coupon' => ['usage_limit' => 1] + $this->coupon()], 'unsupported_or_limited_coupon'],
            [['coupon_type' => 2, 'coupon' => ['code' => str_repeat('A', 21)] + $this->coupon()], 'unsupported_or_limited_coupon'],
            [['store_label' => '=discount'], 'missing_or_unsafe_store_label'],
            [['store_label' => str_repeat('é', 61)], 'missing_or_unsafe_store_label'],
            [['coupon_type' => 2, 'coupon' => $this->coupon(), 'store_label' => '15% off with PUBLIC20'], 'coupon_in_title'],
        ];
        foreach ($cases as [$changes, $reason]) {
            self::assertSame(['rule_id' => 9, 'status' => 'skipped', 'reason' => $reason],
                $mapper->map($changes + $this->rule(), $this->scope(), $now));
        }
    }

    public function testReviewedExportUsesMerchantHeaderAndPrivateExclusiveFile(): void
    {
        $source = $this->createMock(Source::class);
        $source->expects(self::exactly(2))->method('scope')->with('en_us', 'shopping_ads')->willReturn($this->scope());
        $source->expects(self::exactly(2))->method('read')->willReturn([9 => [
            'store_label' => 'Été − 15% off your order', 'coupon_type' => 2, 'coupon' => $this->coupon(),
            'from_date' => gmdate('Y-m-d', time() - 86400), 'to_date' => gmdate('Y-m-d', time() + 86400 * 20),
        ] + $this->rule()]);
        $directory = sys_get_temp_dir() . '/promotion-test-' . bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        mkdir($directory . '/var', 0700);
        mkdir($directory . '/pub', 0700);
        $path = $directory . '/var/promotions.tsv';
        $public = $directory . '/pub/promotions.tsv';
        $file = new File(new DirectoryList($directory));
        $workflow = $this->workflow($source, $file);
        try {
            $preview = $workflow->preview('en_us', 'shopping_ads', [9], 0);
            self::assertStringNotContainsString('PUBLIC20', json_encode($preview, JSON_THROW_ON_ERROR));
            self::assertTrue($preview['rules'][0]['code_required']);
            $export = $workflow->export('en_us', 'shopping_ads', [$preview['rules'][0]['review']], true, $path);
            self::assertSame(['KKSTORE3RULE9'], $export['promotion_ids']);
            self::assertSame(0600, fileperms($path) & 0777);
            $lines = file($path, FILE_IGNORE_NEW_LINES);
            self::assertCount(2, $lines);
            self::assertSame(explode(' ', 'promotion_id product_applicability offer_type long_title promotion_effective_dates '
                . 'redemption_channel promotion_destination generic_redemption_code coupon_value_type percent_off money_off_amount minimum_purchase_amount'),
                explode("\t", $lines[0]));
            $row = array_combine(explode("\t", $lines[0]), explode("\t", $lines[1]));
            self::assertSame('generic_code', $row['offer_type']);
            self::assertSame('PUBLIC20', $row['generic_redemption_code']);
            self::assertSame('Été − 15% off your order', $row['long_title']);
            try {
                $file->write($path, [$row]);
                self::fail('The exporter overwrote an existing file.');
            } catch (LocalizedException) {
                self::assertSame($lines, file($path, FILE_IGNORE_NEW_LINES));
            }
            try {
                $file->write($public, [$row]);
                self::fail('The exporter wrote a file inside the public document root.');
            } catch (LocalizedException) {
                self::assertFileDoesNotExist($public);
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_file($public)) {
                unlink($public);
            }
            rmdir($directory . '/var');
            rmdir($directory . '/pub');
            rmdir($directory);
        }
    }

    public function testExportRejectsMissingConsentAndChangesToAReviewedCoupon(): void
    {
        $rule = ['coupon_type' => 2, 'coupon' => $this->coupon(), 'from_date' => gmdate('Y-m-d', time() - 86400),
            'to_date' => gmdate('Y-m-d', time() + 86400 * 20)] + $this->rule();
        $changed = ['coupon' => ['code' => 'NEW20'] + $this->coupon()] + $rule;
        $source = $this->createMock(Source::class);
        $source->method('scope')->willReturn($this->scope());
        $source->expects(self::exactly(2))->method('read')->willReturn([9 => $rule], [9 => $changed]);
        $file = $this->createMock(File::class);
        $file->expects(self::never())->method('write');
        $workflow = $this->workflow($source, $file);
        $review = $workflow->preview('en_us', 'shopping_ads', [9], 0)['rules'][0]['review'];
        try {
            $workflow->export('en_us', 'shopping_ads', [$review], false, '/ignored.tsv');
            self::fail('The selected rule was exported without confirmation.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('--confirm-public', $error->getMessage());
        }
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Cart rule 9 changed');
        $workflow->export('en_us', 'shopping_ads', [$review], true, '/ignored.tsv');
    }

    public function testConsolePassesStoreAndDestinationAndRefusesMixedActionOptions(): void
    {
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static fn(string $area, callable $run): array => $run());
        $workflow = $this->createMock(Workflow::class);
        $workflow->expects(self::once())->method('preview')->with('en_us', 'free_listings', ['9'], 0)->willReturn(['rules' => []]);
        $workflow->expects(self::never())->method('export');
        $command = new CommandTester(new Promotions($state, $workflow));
        self::assertSame(0, $command->execute([
            'action' => 'preview', '--store' => 'en_us', '--destination' => 'free_listings', '--rule' => ['9'],
        ]));
        self::assertSame(['rules' => []], json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR));
        self::assertSame(1, $command->execute(['action' => 'export', '--store' => 'en_us', '--rule' => ['9']]));
        self::assertStringContainsString('Use --rule and --after for preview', $command->getDisplay());
    }

    private function workflow(Source $source, File $file): Workflow
    {
        $signer = $this->createStub(EncryptorInterface::class);
        $signer->method('hash')->willReturnCallback(static fn(string $value): string => hash_hmac('sha256', $value, 'test-signing-key'));
        return new Workflow($source, new Mapper(), $file, $signer);
    }

    private function scope(): array
    {
        return ['store_id' => 3, 'website_id' => 8, 'store_code' => 'en_us', 'locale' => 'en_US', 'destination' => 'shopping_ads',
            'timezone' => new DateTimeZone('America/New_York'), 'currency' => 'USD', 'single_currency' => true,
            'public_group_ids' => [0, 1, 2]];
    }

    private function rule(): array
    {
        return ['rule_id' => 9, 'is_active' => 1, 'from_date' => '2026-03-07', 'to_date' => '2026-03-10',
            'website_ids' => [8], 'customer_group_ids' => [0, 1, 2], 'conditions_serialized' => $this->tree(Combine::class),
            'actions_serialized' => $this->tree(ProductCombine::class), 'product_ids' => null, 'discount_qty' => null,
            'discount_step' => 0, 'apply_to_shipping' => 0, 'simple_free_shipping' => 0, 'simple_action' => 'by_percent',
            'discount_amount' => '15.0000', 'uses_per_customer' => 0, 'uses_per_coupon' => 0, 'use_auto_generation' => 0,
            'coupon_type' => 1, 'coupon' => null, 'store_label' => '15% off your order'];
    }

    private function tree(string $root, array $conditions = []): string
    {
        return json_encode(['type' => $root, 'attribute' => null, 'operator' => null, 'value' => '1',
            'is_value_processed' => null, 'aggregator' => 'all', 'conditions' => $conditions], JSON_THROW_ON_ERROR);
    }

    private function subtotal(string $amount): array
    {
        return ['type' => Address::class, 'attribute' => 'base_subtotal', 'operator' => '>=', 'value' => $amount,
            'is_value_processed' => false];
    }

    private function coupon(): array
    {
        return ['code' => 'PUBLIC20', 'type' => 0, 'usage_limit' => null, 'usage_per_customer' => 0, 'expiration_date' => null];
    }
}
