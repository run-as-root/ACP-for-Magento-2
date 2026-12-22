<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Offer;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

final class OfferTest extends TestCase
{
    use StubsMagicMethods;

    public function test_offer_names_total_currency_and_shipping_option(): void
    {
        $this->assertSame('5760 EUR flatrate_flatrate', $this->describe(57.6, 'EUR', 'flatrate_flatrate'));
    }

    public function test_float_noise_does_not_change_the_offer(): void
    {
        $this->assertSame(
            $this->describe(0.3, 'EUR', 'flatrate_flatrate'),
            $this->describe(0.1 + 0.2, 'EUR', 'flatrate_flatrate')
        );
    }

    public function test_another_shipping_option_at_the_same_price_is_another_offer(): void
    {
        $this->assertNotSame(
            $this->describe(57.6, 'EUR', 'flatrate_flatrate'),
            $this->describe(57.6, 'EUR', 'tablerate_bestway')
        );
    }

    public function test_virtual_quotes_have_no_shipping_option(): void
    {
        $this->assertSame('5760 EUR', $this->describe(57.6, 'EUR', 'flatrate_flatrate', true));
    }

    private function describe(float $total, string $currency, string $method, bool $virtual = false): string
    {
        $address = $this->createMock(Address::class);
        $this->stub($address, 'getShippingMethod', $method);
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getGrandTotal', $total);
        $this->stub($quote, 'getQuoteCurrencyCode', $currency);
        $this->stub($quote, 'isVirtual', $virtual);
        $this->stub($quote, 'getShippingAddress', $address);

        return (new Offer(new MinorUnits()))->describe($quote);
    }
}
