<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render;

use Magento\Framework\Url;
use Magento\Sales\Model\Order;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

/**
 * Builds the protocol's order object, for the completed session and for webhooks.
 */
class OrderRenderer
{
    public function __construct(
        private readonly MinorUnits $minorUnits,
        private readonly Totals $totals,
        private readonly Url $urlBuilder
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function render(Order $order, Session $session): array
    {
        $currency = (string)$order->getOrderCurrencyCode();
        $result = [
            'type' => 'order',
            'id' => (string)$order->getIncrementId(),
            'checkout_session_id' => $session->publicId,
            'order_number' => (string)$order->getIncrementId(),
            // Guests look their order up with the order number, email and last name.
            'permalink_url' => $this->urlBuilder->getUrl(
                'sales/guest/form',
                ['_scope' => (int)$order->getStoreId(), '_nosid' => true]
            ),
            'status' => $this->status($order),
            'confirmation' => [
                'confirmation_number' => (string)$order->getIncrementId(),
                'confirmation_email_sent' => (bool)$order->getEmailSent(),
            ],
        ];
        if (isset($session->data['order_notes']) && $session->data['order_notes'] !== '') {
            $result['confirmation']['order_notes'] = $session->data['order_notes'];
        }

        $result['line_items'] = $this->lineItems($order, $currency);
        $result['fulfillments'] = $this->fulfillments($order);
        $result['adjustments'] = $this->adjustments($order, $currency);
        $result['totals'] = $this->orderTotals($order, $currency);

        return $result;
    }

    private function status(Order $order): string
    {
        return match ($order->getState()) {
            Order::STATE_CANCELED, Order::STATE_CLOSED => 'canceled',
            Order::STATE_HOLDED, Order::STATE_PAYMENT_REVIEW => 'manual_review',
            Order::STATE_COMPLETE => $order->getIsVirtual() ? 'delivered' : 'shipped',
            Order::STATE_PROCESSING => $order->hasShipments() ? 'shipped' : 'confirmed',
            default => 'created',
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function lineItems(Order $order, string $currency): array
    {
        $lines = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $ordered = (int)$item->getQtyOrdered();
            $lines[] = [
                'id' => $this->lineId($item),
                'title' => (string)$item->getName(),
                'product_id' => (string)$item->getSku(),
                'quantity' => [
                    'ordered' => $ordered,
                    'current' => max(0, $ordered - (int)$item->getQtyCanceled() - (int)$item->getQtyRefunded()),
                    'fulfilled' => (int)$item->getQtyShipped(),
                ],
                'unit_price' => $this->minorUnits->fromAmount($item->getPrice(), $currency),
                'subtotal' => $this->minorUnits->fromAmount($item->getRowTotal(), $currency),
            ];
        }

        return $lines;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fulfillments(Order $order): array
    {
        $fulfillments = [];
        foreach ($order->getShipmentsCollection() ?: [] as $shipment) {
            $fulfillment = [
                'id' => 'shipment_' . $shipment->getIncrementId(),
                'type' => 'shipping',
                'status' => 'shipped',
                'line_items' => [],
            ];
            foreach ($shipment->getAllItems() as $shipmentItem) {
                $orderItem = $shipmentItem->getOrderItem();
                if ($orderItem === null || $orderItem->getParentItemId()) {
                    continue;
                }
                $fulfillment['line_items'][] = [
                    'id' => $this->lineId($orderItem),
                    'quantity' => (int)$shipmentItem->getQty(),
                ];
            }
            foreach ($shipment->getAllTracks() as $track) {
                $fulfillment['carrier'] = (string)$track->getTitle();
                $fulfillment['tracking_number'] = (string)$track->getTrackNumber();
                break;
            }
            $fulfillment['events'] = [[
                'id' => 'shipped_' . $shipment->getIncrementId(),
                'type' => 'shipped',
                'occurred_at' => $this->date((string)$shipment->getCreatedAt()),
            ]];
            $fulfillments[] = $fulfillment;
        }

        return $fulfillments;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function adjustments(Order $order, string $currency): array
    {
        $adjustments = [];
        foreach ($order->getCreditmemosCollection() ?: [] as $creditmemo) {
            $adjustments[] = [
                'id' => 'creditmemo_' . $creditmemo->getIncrementId(),
                'type' => 'refund',
                'occurred_at' => $this->date((string)$creditmemo->getCreatedAt()),
                'status' => 'completed',
                'amount' => $this->minorUnits->fromAmount($creditmemo->getGrandTotal(), $currency),
                'currency' => strtolower($currency),
            ];
        }

        return $adjustments;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function orderTotals(Order $order, string $currency): array
    {
        $amount = fn (mixed $value): int => $this->minorUnits->fromAmount((float)$value, $currency);
        // Net of tax, like the session totals.
        $discount = $amount(
            abs((float)$order->getDiscountAmount()) - (float)$order->getDiscountTaxCompensationAmount()
        );
        $subtotal = $amount($order->getSubtotal());

        $totals = [$this->totals->total('items_base_amount', (string)__('Item(s) total'), $subtotal)];
        if ($discount !== 0) {
            $totals[] = $this->totals->total('discount', (string)__('Discount'), $discount);
        }
        $totals[] = $this->totals->total('subtotal', (string)__('Subtotal'), $subtotal - $discount);
        if (!$order->getIsVirtual()) {
            $shipping = $amount($order->getShippingAmount());
            $totals[] = $this->totals->total('fulfillment', (string)__('Shipping'), $shipping);
        }
        $totals[] = $this->totals->total('tax', (string)__('Tax'), $amount($order->getTaxAmount()));
        $totals[] = $this->totals->total('total', (string)__('Total'), $amount($order->getGrandTotal()));
        if ((float)$order->getTotalRefunded() > 0) {
            $refunded = $amount($order->getTotalRefunded());
            $totals[] = $this->totals->total('amount_refunded', (string)__('Refunded'), $refunded);
        }

        return $totals;
    }

    private function lineId(\Magento\Sales\Model\Order\Item $item): string
    {
        // The same id the line had in the checkout session.
        return 'li_' . ($item->getQuoteItemId() ?: $item->getId());
    }

    private function date(string $date): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($date . ' UTC'));
    }
}
