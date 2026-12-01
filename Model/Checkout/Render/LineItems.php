<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render;

use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Quote\Model\Quote;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

/**
 * The line items of a session: the items in the quote, followed by requested items that could not be added.
 */
class LineItems
{
    public function __construct(
        private readonly Totals $totals,
        private readonly MinorUnits $minorUnits,
        private readonly MediaConfig $mediaConfig
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function render(Session $session, ?Quote $quote): array
    {
        $lines = [];
        $currency = $quote === null ? '' : (string)$quote->getQuoteCurrencyCode();

        foreach ($quote?->getAllVisibleItems() ?? [] as $item) {
            $unitAmount = $this->minorUnits->fromAmount($item->getCalculationPrice(), $currency);
            $line = [
                'id' => 'li_' . $item->getId(),
                'item' => [
                    'id' => (string)$item->getSku(),
                    'name' => (string)$item->getName(),
                    'unit_amount' => $unitAmount,
                ],
                'quantity' => (int)$item->getQty(),
                'name' => (string)$item->getName(),
                'unit_amount' => $unitAmount,
                'sku' => (string)$item->getSku(),
            ];
            $image = (string)($item->getProduct()->getData('small_image') ?: $item->getProduct()->getData('thumbnail'));
            if ($image !== '' && $image !== 'no_selection') {
                $line['images'] = [$this->mediaConfig->getMediaUrl($image)];
            }
            $lines[] = $line + ['totals' => $this->totals->forItem($item, $currency)];
        }

        $quantities = array_column($session->data['items'] ?? [], 'quantity', 'id');
        foreach ($session->data['unavailable'] ?? [] as $sku => $failure) {
            $quantity = (int)($quantities[$sku] ?? 1);
            $unitAmount = $this->minorUnits->fromAmount($failure['unit_amount'], $currency);
            $line = [
                'id' => 'li_unavailable_' . substr(hash('sha256', (string)$sku), 0, 12),
                'item' => ['id' => (string)$sku, 'name' => $failure['name'], 'unit_amount' => $unitAmount],
                'quantity' => $quantity,
                'name' => $failure['name'],
                'unit_amount' => $unitAmount,
                'sku' => (string)$sku,
            ];
            if ($failure['code'] === 'out_of_stock') {
                $line['availability_status'] = 'out_of_stock';
            }
            // Not part of the order, so it does not count towards the session totals.
            $lines[] = $line + ['totals' => $this->totals->lineTotals(0, 0, 0)];
        }

        return $lines;
    }
}
