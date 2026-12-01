<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Feed;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Config;

final class ConfigTest extends TestCase
{
    public function test_values_are_read_for_the_given_store(): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects($this->once())
            ->method('getValue')
            ->with('acp/product_feed/seller_name', ScopeInterface::SCOPE_STORE, 3)
            ->willReturn('Northline');

        $this->assertSame('Northline', (new Config($scopeConfig))->getSellerName(3));
    }

    public function test_seller_name_falls_back_to_store_information(): void
    {
        $config = $this->createConfig(['general/store_information/name' => 'Main Shop']);

        $this->assertSame('Main Shop', $config->getSellerName(1));
    }

    public function test_countries_fall_back_and_are_upper_cased(): void
    {
        $config = $this->createConfig(['general/country/default' => 'de']);

        $this->assertSame('DE', $config->getStoreCountry(1));
        $this->assertSame(['DE'], $config->getTargetCountries(1));
    }

    public function test_target_countries_are_read_from_the_multiselect(): void
    {
        $config = $this->createConfig([
            'acp/product_feed/store_country' => 'DE',
            'acp/product_feed/target_countries' => 'DE,AT, CH',
        ]);

        $this->assertSame(['DE', 'AT', 'CH'], $config->getTargetCountries(1));
    }

    public function test_accepts_returns_distinguishes_no_from_not_specified(): void
    {
        $this->assertNull($this->createConfig([])->getAcceptsReturns(1));
        $this->assertFalse($this->createConfig(['acp/product_feed/accepts_returns' => '0'])->getAcceptsReturns(1));
        $this->assertTrue($this->createConfig(['acp/product_feed/accepts_returns' => '1'])->getAcceptsReturns(1));
    }

    public function test_urls_must_be_absolute_http_urls(): void
    {
        $config = $this->createConfig([
            'acp/product_feed/return_policy_url' => '/returns',
            'acp/product_feed/terms_url' => 'https://example.com/terms',
        ]);

        $this->assertNull($config->getReturnPolicyUrl(1));
        $this->assertSame('https://example.com/terms', $config->getTermsUrl(1));
    }

    public function test_weight_unit_is_mapped_to_feed_units(): void
    {
        $this->assertSame('kg', $this->createConfig(['general/locale/weight_unit' => 'kgs'])->getWeightUnit(1));
        $this->assertSame('lb', $this->createConfig(['general/locale/weight_unit' => 'lbs'])->getWeightUnit(1));
    }

    public function test_max_products_has_a_default(): void
    {
        $this->assertSame(1000, $this->createConfig([])->getMaxProducts(1));
        $this->assertSame(50, $this->createConfig(['acp/product_feed/max_products' => '50'])->getMaxProducts(1));
    }

    /**
     * @param array<string, string> $values
     */
    private function createConfig(array $values): Config
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => $values[$path] ?? null
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path) => !empty($values[$path])
        );

        return new Config($scopeConfig);
    }
}
