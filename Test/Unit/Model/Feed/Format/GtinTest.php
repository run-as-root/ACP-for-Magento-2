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
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\Gtin;

final class GtinTest extends TestCase
{
    /**
     * @dataProvider gtinProvider
     */
    #[DataProvider('gtinProvider')]
    public function test_normalize(?string $value, ?string $expected): void
    {
        $this->assertSame($expected, (new Gtin())->normalize($value));
    }

    public static function gtinProvider(): array
    {
        return [
            'EAN-13' => ['4006381333931', '4006381333931'],
            'UPC-A' => ['036000291452', '036000291452'],
            'EAN-8' => ['73513537', '73513537'],
            'GTIN-14' => ['10614141000415', '10614141000415'],
            'spaces and dashes are removed' => ['4006381-333 931', '4006381333931'],
            'wrong check digit' => ['4006381333932', null],
            'wrong length' => ['12345', null],
            'not numeric' => ['ABC6381333931', null],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }
}
