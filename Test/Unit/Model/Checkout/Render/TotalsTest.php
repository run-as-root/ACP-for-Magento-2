<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout\Render;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render\Totals;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

final class TotalsTest extends TestCase
{
    use StubsMagicMethods;

    public function test_line_totals_add_up(): void
    {
        $totals = $this->amounts((new Totals(new MinorUnits()))->lineTotals(6000, 600, 1026));

        $this->assertSame(
            ['items_base_amount' => 6000, 'discount' => 600, 'subtotal' => 5400, 'tax' => 1026, 'total' => 6426],
            $totals
        );
    }

    public function test_item_discount_is_reported_net_of_tax(): void
    {
        // Catalog prices include tax: 100.00 net, 10 % off the gross price of 119.00.
        $item = $this->createItem(100.0, 11.9, 17.1, 1.9);

        $this->assertSame(
            ['base' => 10000, 'discount' => 1000, 'tax' => 1710],
            (new Totals(new MinorUnits()))->itemAmounts($item, 'EUR')
        );
    }

    public function test_quote_totals_with_shipping(): void
    {
        $quote = $this->createQuote([$this->createItem(40.0, 0.0, 7.6)], 57.6, false, 7.6, 10.0);

        $this->assertSame(
            ['items_base_amount' => 4000, 'subtotal' => 4000, 'fulfillment' => 1000, 'tax' => 760, 'total' => 5760],
            $this->amounts((new Totals(new MinorUnits()))->forQuote($quote))
        );
    }

    public function test_virtual_quote_has_no_fulfillment_line(): void
    {
        $quote = $this->createQuote([$this->createItem(9.99, 0.0, 1.9)], 11.89, true, 1.9, 0.0);

        $this->assertSame(
            ['items_base_amount' => 999, 'subtotal' => 999, 'tax' => 190, 'total' => 1189],
            $this->amounts((new Totals(new MinorUnits()))->forQuote($quote))
        );
    }

    public function test_discount_and_surcharge_of_other_modules(): void
    {
        // 2.00 payment surcharge added by another module's total collector.
        $quote = $this->createQuote([$this->createItem(60.0, 6.0, 10.26)], 76.26, false, 10.26, 10.0);

        $this->assertSame(
            [
                'items_base_amount' => 6000,
                'items_discount' => 600,
                'subtotal' => 5400,
                'fulfillment' => 1000,
                'tax' => 1026,
                'fee' => 200,
                'total' => 7626,
            ],
            $this->amounts((new Totals(new MinorUnits()))->forQuote($quote))
        );
    }

    public function test_every_total_is_an_integer_with_a_label(): void
    {
        $quote = $this->createQuote([$this->createItem(40.0, 0.0, 7.6)], 57.6, false, 7.6, 10.0);

        foreach ((new Totals(new MinorUnits()))->forQuote($quote) as $total) {
            $this->assertIsInt($total['amount']);
            $this->assertNotSame('', $total['display_text']);
        }
    }

    /**
     * @param Item[] $items
     */
    private function createQuote(array $items, float $grandTotal, bool $virtual, float $tax, float $shipping): Quote
    {
        $address = $this->createMock(Address::class);
        $this->stub($address, 'getTaxAmount', $tax);
        $this->stub($address, 'getShippingMethod', $virtual ? null : 'flatrate_flatrate');
        $this->stub($address, 'getShippingAmount', $shipping);
        $this->stub($address, 'getShippingDiscountAmount', 0.0);
        $this->stub($address, 'getShippingDiscountTaxCompensationAmount', 0.0);

        $quote = $this->createMock(Quote::class);
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->method('isVirtual')->willReturn($virtual);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getBillingAddress')->willReturn($address);
        $this->stub($quote, 'getQuoteCurrencyCode', 'EUR');
        $this->stub($quote, 'getGrandTotal', $grandTotal);

        return $quote;
    }

    private function createItem(float $rowTotal, float $discount, float $tax, float $compensation = 0.0): Item
    {
        $item = $this->createMock(Item::class);
        $this->stub($item, 'getHasChildren', false);
        $this->stub($item, 'getRowTotal', $rowTotal);
        $this->stub($item, 'getDiscountAmount', $discount);
        $this->stub($item, 'getDiscountTaxCompensationAmount', $compensation);
        $this->stub($item, 'getTaxAmount', $tax);

        return $item;
    }

    /**
     * @param array<int, array<string, mixed>> $totals
     * @return array<string, int>
     */
    private function amounts(array $totals): array
    {
        return array_column($totals, 'amount', 'type');
    }
}
