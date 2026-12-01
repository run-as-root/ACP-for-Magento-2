<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Tax\Helper\Data as TaxHelper;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

/**
 * Fulfillment options of a quote: its shipping rates, or digital delivery for a virtual quote.
 */
class Fulfillment
{
    public const DIGITAL_OPTION_ID = 'digital';

    public function __construct(
        private readonly Totals $totals,
        private readonly MinorUnits $minorUnits,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly TaxHelper $taxHelper
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function options(Quote $quote): array
    {
        if (!$quote->hasItems()) {
            return [];
        }
        if ($quote->isVirtual()) {
            return [[
                'type' => 'digital',
                'id' => self::DIGITAL_OPTION_ID,
                'title' => (string)__('Digital delivery'),
                'totals' => [$this->totals->total('total', (string)__('Digital delivery'), 0)],
            ]];
        }

        $currency = (string)$quote->getQuoteCurrencyCode();
        $address = $quote->getShippingAddress();
        $options = [];
        foreach ($address->getAllShippingRates() as $rate) {
            if ($rate->getErrorMessage()) {
                continue;
            }
            // Rates are stored in the base currency and without tax. The option shows what the buyer pays.
            $price = $this->priceCurrency->convert((float)$rate->getPrice(), $quote->getStore(), $currency);
            $price = (float)$this->taxHelper->getShippingPrice(
                $price,
                true,
                $address,
                $quote->getCustomerTaxClassId(),
                $quote->getStore()
            );
            $title = trim($rate->getCarrierTitle() . ' - ' . $rate->getMethodTitle(), ' -');
            $options[] = [
                'type' => 'shipping',
                'id' => (string)$rate->getCode(),
                'title' => $title,
                'carrier' => (string)$rate->getCarrierTitle(),
                'totals' => [
                    $this->totals->total('total', $title, $this->minorUnits->fromAmount($price, $currency)),
                ],
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function selected(Quote $quote): array
    {
        $itemIds = array_map(
            static fn ($item): string => (string)$item->getSku(),
            array_values($quote->getAllVisibleItems())
        );
        if ($itemIds === []) {
            return [];
        }
        if ($quote->isVirtual()) {
            return [['type' => 'digital', 'option_id' => self::DIGITAL_OPTION_ID, 'item_ids' => $itemIds]];
        }

        $method = (string)$quote->getShippingAddress()->getShippingMethod();

        return $method === '' ? [] : [['type' => 'shipping', 'option_id' => $method, 'item_ids' => $itemIds]];
    }
}
