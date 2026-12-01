<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Currency;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;

final class MinorUnitsTest extends TestCase
{
    /**
     * @dataProvider amountProvider
     */
    #[DataProvider('amountProvider')]
    public function test_from_amount(float|string|null $amount, string $currency, int $expected): void
    {
        $this->assertSame($expected, (new MinorUnits())->fromAmount($amount, $currency));
    }

    public static function amountProvider(): array
    {
        return [
            'cents' => [19.99, 'EUR', 1999],
            'float noise' => [57.6, 'eur', 5760],
            'string from the database' => ['12.5000', 'USD', 1250],
            'rounds half up' => [0.125, 'USD', 13],
            'zero decimal currency' => [1500.0, 'JPY', 1500],
            'three decimal currency' => [1.5, 'KWD', 1500],
            'null is zero' => [null, 'EUR', 0],
            'negative' => [-7.25, 'EUR', -725],
        ];
    }
}
