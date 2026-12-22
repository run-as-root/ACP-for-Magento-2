<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Quote\Model\Quote;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

/**
 * What the buyer agrees to when the agent completes a session: total, currency and shipping option.
 *
 * Magento recalculates a quote on completion, so an expired promotion, a new carrier rate or a tax rule can change
 * it after the agent has shown it to the buyer. Comparing two descriptions tells whether that happened.
 */
class Offer
{
    public function __construct(
        private readonly MinorUnits $minorUnits
    ) {
    }

    public function describe(Quote $quote): string
    {
        $currency = strtoupper((string)$quote->getQuoteCurrencyCode());
        $shipping = $quote->isVirtual() ? '' : (string)$quote->getShippingAddress()->getShippingMethod();

        return trim(sprintf(
            '%d %s %s',
            $this->minorUnits->fromAmount($quote->getGrandTotal(), $currency),
            $currency,
            $shipping
        ));
    }
}
