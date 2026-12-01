<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Feed\Format;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\Money;

final class MoneyTest extends TestCase
{
    /**
     * @dataProvider amountProvider
     */
    #[DataProvider('amountProvider')]
    public function test_format(float $amount, string $currency, string $expected): void
    {
        $this->assertSame($expected, (new Money(new \RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits()))->format($amount, $currency));
    }

    public static function amountProvider(): array
    {
        return [
            'two decimals' => [79.99, 'USD', '79.99 USD'],
            'pads decimals' => [18.0, 'EUR', '18.00 EUR'],
            'no thousands separator' => [1234.5, 'eur', '1234.50 EUR'],
            'rounds' => [10.005, 'USD', '10.01 USD'],
            'zero decimal currency' => [1500.0, 'JPY', '1500 JPY'],
            'three decimal currency' => [1.5, 'KWD', '1.500 KWD'],
        ];
    }
}
