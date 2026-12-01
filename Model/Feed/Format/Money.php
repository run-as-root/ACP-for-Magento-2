<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format;

/**
 * Formats amounts the way the product feed expects them: "79.99 USD".
 */
class Money
{
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];
    private const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public function format(float $amount, string $currencyCode): string
    {
        $currencyCode = strtoupper($currencyCode);

        return number_format($amount, $this->getDecimals($currencyCode), '.', '') . ' ' . $currencyCode;
    }

    private function getDecimals(string $currencyCode): int
    {
        if (in_array($currencyCode, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }

        return in_array($currencyCode, self::THREE_DECIMAL_CURRENCIES, true) ? 3 : 2;
    }
}
