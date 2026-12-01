<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format;

use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

/**
 * Formats amounts the way the product feed expects them: "79.99 USD".
 */
class Money
{
    public function __construct(
        private readonly MinorUnits $minorUnits
    ) {
    }

    public function format(float $amount, string $currencyCode): string
    {
        $currencyCode = strtoupper($currencyCode);

        return number_format($amount, $this->minorUnits->getDecimals($currencyCode), '.', '') . ' ' . $currencyCode;
    }
}
