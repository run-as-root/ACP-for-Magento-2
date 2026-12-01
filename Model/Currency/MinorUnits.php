<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Currency;

/**
 * Converts amounts to the minor units of a currency (cents for EUR, whole yen for JPY).
 */
class MinorUnits
{
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];
    private const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public function getDecimals(string $currencyCode): int
    {
        $currencyCode = strtoupper($currencyCode);
        if (in_array($currencyCode, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }

        return in_array($currencyCode, self::THREE_DECIMAL_CURRENCIES, true) ? 3 : 2;
    }

    public function fromAmount(float|string|null $amount, string $currencyCode): int
    {
        return (int)round((float)$amount * (10 ** $this->getDecimals($currencyCode)));
    }
}
