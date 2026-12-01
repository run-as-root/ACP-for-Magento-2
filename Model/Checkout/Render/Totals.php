<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

/**
 * Totals of a quote in the protocol's shape: integers in minor units, net amounts with tax as its own line.
 */
class Totals
{
    public function __construct(
        private readonly MinorUnits $minorUnits
    ) {
    }

    /**
     * @return array{base: int, discount: int, tax: int}
     */
    public function itemAmounts(Item $item, string $currency): array
    {
        $rows = $item->getHasChildren() && $item->isChildrenCalculated() ? $item->getChildren() : [$item];
        $base = $discount = $tax = 0.0;
        foreach ($rows as $row) {
            $base += (float)$row->getRowTotal();
            // Net of tax: Magento stores the gross discount and the tax it took back separately.
            $discount += (float)$row->getDiscountAmount() - (float)$row->getDiscountTaxCompensationAmount();
            $tax += (float)$row->getTaxAmount();
        }

        return [
            'base' => $this->minorUnits->fromAmount($base, $currency),
            'discount' => $this->minorUnits->fromAmount($discount, $currency),
            'tax' => $this->minorUnits->fromAmount($tax, $currency),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forItem(Item $item, string $currency): array
    {
        $amounts = $this->itemAmounts($item, $currency);

        return $this->lineTotals($amounts['base'], $amounts['discount'], $amounts['tax']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function lineTotals(int $base, int $discount, int $tax): array
    {
        return [
            $this->total('items_base_amount', (string)__('Base Amount'), $base),
            $this->total('discount', (string)__('Discount'), $discount),
            $this->total('subtotal', (string)__('Subtotal'), $base - $discount),
            $this->total('tax', (string)__('Tax'), $tax),
            $this->total('total', (string)__('Total'), $base - $discount + $tax),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forQuote(Quote $quote): array
    {
        $currency = (string)$quote->getQuoteCurrencyCode();
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();

        $base = $discount = 0;
        foreach ($quote->getAllVisibleItems() as $item) {
            $amounts = $this->itemAmounts($item, $currency);
            $base += $amounts['base'];
            $discount += $amounts['discount'];
        }
        $tax = $this->minorUnits->fromAmount($address->getTaxAmount(), $currency);
        $grandTotal = $this->minorUnits->fromAmount($quote->getGrandTotal(), $currency);

        $totals = [$this->total('items_base_amount', (string)__('Item(s) total'), $base)];
        if ($discount !== 0) {
            $totals[] = $this->total('items_discount', (string)__('Discount'), $discount);
        }
        $totals[] = $this->total('subtotal', (string)__('Subtotal'), $base - $discount);
        $sum = $base - $discount + $tax;

        if (!$quote->isVirtual() && $address->getShippingMethod()) {
            $shipping = $this->minorUnits->fromAmount(
                (float)$address->getShippingAmount()
                - (float)$address->getShippingDiscountAmount()
                + (float)$address->getShippingDiscountTaxCompensationAmount(),
                $currency
            );
            $totals[] = $this->total('fulfillment', (string)__('Shipping'), $shipping);
            $sum += $shipping;
        }
        $totals[] = $this->total('tax', (string)__('Tax'), $tax);

        // Whatever other modules add to or take off the grand total (surcharges, store credit, ...).
        $rest = $grandTotal - $sum;
        if ($rest > 0) {
            $totals[] = $this->total('fee', (string)__('Other charges'), $rest);
        } elseif ($rest < 0) {
            $totals[] = $this->total('discount', (string)__('Other deductions'), -$rest);
        }
        $totals[] = $this->total('total', (string)__('Total'), $grandTotal);

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    public function total(string $type, string $displayText, int $amount): array
    {
        return ['type' => $type, 'display_text' => $displayText, 'amount' => $amount];
    }
}
