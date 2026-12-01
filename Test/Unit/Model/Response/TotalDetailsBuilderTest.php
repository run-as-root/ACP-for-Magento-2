<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Response;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;
use RunAsRoot\AgenticCommerceProtocol\Model\Response\TotalDetailsBuilder;

final class TotalDetailsBuilderTest extends TestCase
{
    use StubsMagicMethods;

    private TotalDetailsBuilder $totalDetailsBuilder;

    protected function setUp(): void
    {
        $this->totalDetailsBuilder = new TotalDetailsBuilder();
    }

    public function test_build_converts_all_amounts_to_cents(): void
    {
        $shippingAddress = $this->createMock(Address::class);
        $this->stub($shippingAddress, 'getShippingAmount', 10.00); // $10.00 shipping
        $this->stub($shippingAddress, 'getTaxAmount', 8.75); // $8.75 tax

        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');
        $this->stub($quote, 'getTotalsCollectedFlag', true);
        $this->stub($quote, 'getSubtotal', 100.00); // $100 subtotal
        $this->stub($quote, 'getSubtotalWithDiscount', 90.00); // $10 discount
        $this->stub($quote, 'getGrandTotal', 108.75); // $108.75 total
        $this->stub($quote, 'getShippingAddress', $shippingAddress);

        $result = $this->totalDetailsBuilder->build($quote);

        // Verify cents conversion
        $this->assertSame(10000, $result['subtotal_amount']['amount']); // $100
        $this->assertSame(1000, $result['shipping_amount']['amount']); // $10
        $this->assertSame(875, $result['tax_amount']['amount']); // $8.75
        $this->assertSame(1000, $result['discount_amount']['amount']); // $10 discount
        $this->assertSame(10875, $result['total_amount']['amount']); // $108.75

        // Verify all are integers
        $this->assertIsInt($result['subtotal_amount']['amount']);
        $this->assertIsInt($result['shipping_amount']['amount']);
        $this->assertIsInt($result['tax_amount']['amount']);
        $this->assertIsInt($result['discount_amount']['amount']);
        $this->assertIsInt($result['total_amount']['amount']);
    }

    public function test_build_includes_all_required_fields(): void
    {
        $shippingAddress = $this->createMock(Address::class);
        $this->stub($shippingAddress, 'getShippingAmount', 5.00);
        $this->stub($shippingAddress, 'getTaxAmount', 0.00);

        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'EUR');
        $this->stub($quote, 'getTotalsCollectedFlag', true);
        $this->stub($quote, 'getSubtotal', 50.00);
        $this->stub($quote, 'getSubtotalWithDiscount', 50.00);
        $this->stub($quote, 'getGrandTotal', 55.00);
        $this->stub($quote, 'getShippingAddress', $shippingAddress);

        $result = $this->totalDetailsBuilder->build($quote);

        $this->assertArrayHasKey('subtotal_amount', $result);
        $this->assertArrayHasKey('shipping_amount', $result);
        $this->assertArrayHasKey('tax_amount', $result);
        $this->assertArrayHasKey('discount_amount', $result);
        $this->assertArrayHasKey('total_amount', $result);

        // Verify currency in all amounts
        $this->assertEquals('EUR', $result['subtotal_amount']['currency']);
        $this->assertEquals('EUR', $result['shipping_amount']['currency']);
        $this->assertEquals('EUR', $result['tax_amount']['currency']);
    }

    public function test_build_handles_zero_discount(): void
    {
        $shippingAddress = $this->createMock(Address::class);
        $this->stub($shippingAddress, 'getShippingAmount', 0.00);
        $this->stub($shippingAddress, 'getTaxAmount', 0.00);

        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');
        $this->stub($quote, 'getTotalsCollectedFlag', true);
        $this->stub($quote, 'getSubtotal', 100.00);
        $this->stub($quote, 'getSubtotalWithDiscount', 100.00); // No discount
        $this->stub($quote, 'getGrandTotal', 100.00);
        $this->stub($quote, 'getShippingAddress', $shippingAddress);

        $result = $this->totalDetailsBuilder->build($quote);

        $this->assertSame(0, $result['discount_amount']['amount']);
    }

    public function test_build_handles_no_shipping_address(): void
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');
        $this->stub($quote, 'getTotalsCollectedFlag', true);
        $this->stub($quote, 'getSubtotal', 50.00);
        $this->stub($quote, 'getSubtotalWithDiscount', 50.00);
        $this->stub($quote, 'getGrandTotal', 50.00);
        $this->stub($quote, 'getShippingAddress', null);

        $result = $this->totalDetailsBuilder->build($quote);

        // Should default to 0 for shipping and tax
        $this->assertSame(0, $result['shipping_amount']['amount']);
        $this->assertSame(0, $result['tax_amount']['amount']);
        $this->assertSame(5000, $result['subtotal_amount']['amount']);
    }
}
