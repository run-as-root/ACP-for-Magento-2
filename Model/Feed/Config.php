<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Product feed settings, read for a specific store view.
 */
class Config
{
    private const XML_PATH_MODULE_ENABLED = 'acp/general/enabled';
    private const XML_PATH_PREFIX = 'acp/product_feed/';
    private const XML_PATH_STORE_NAME = 'general/store_information/name';
    private const XML_PATH_STORE_COUNTRY = 'general/store_information/country_id';
    private const XML_PATH_DEFAULT_COUNTRY = 'general/country/default';
    private const XML_PATH_WEIGHT_UNIT = 'general/locale/weight_unit';
    private const DEFAULT_MAX_PRODUCTS = 1000;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_PREFIX . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function isCheckoutEnabled(int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_MODULE_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @return int[]
     */
    public function getCategoryIds(int $storeId): array
    {
        return array_map('intval', $this->getList('categories', $storeId));
    }

    public function getMaxProducts(int $storeId): int
    {
        return (int)$this->getValue('max_products', $storeId) ?: self::DEFAULT_MAX_PRODUCTS;
    }

    public function getSellerName(int $storeId): ?string
    {
        return $this->getValue('seller_name', $storeId)
            ?? $this->getGlobalValue(self::XML_PATH_STORE_NAME, $storeId);
    }

    public function getBrandAttribute(int $storeId): ?string
    {
        return $this->getValue('brand_attribute', $storeId);
    }

    public function getDefaultBrand(int $storeId): ?string
    {
        return $this->getValue('default_brand', $storeId);
    }

    public function getGtinAttribute(int $storeId): ?string
    {
        return $this->getValue('gtin_attribute', $storeId);
    }

    public function getMpnAttribute(int $storeId): ?string
    {
        return $this->getValue('mpn_attribute', $storeId);
    }

    public function getStoreCountry(int $storeId): ?string
    {
        $country = $this->getValue('store_country', $storeId)
            ?? $this->getGlobalValue(self::XML_PATH_STORE_COUNTRY, $storeId)
            ?? $this->getGlobalValue(self::XML_PATH_DEFAULT_COUNTRY, $storeId);

        return $country === null ? null : strtoupper($country);
    }

    /**
     * @return string[]
     */
    public function getTargetCountries(int $storeId): array
    {
        $countries = array_map('strtoupper', $this->getList('target_countries', $storeId));
        if ($countries === [] && $this->getStoreCountry($storeId) !== null) {
            $countries = [$this->getStoreCountry($storeId)];
        }

        return array_values(array_unique($countries));
    }

    /**
     * Null means "not specified": the field is then left out of the feed.
     */
    public function getAcceptsReturns(int $storeId): ?bool
    {
        $value = $this->getValue('accepts_returns', $storeId);

        return $value === null ? null : $value === '1';
    }

    public function getReturnDays(int $storeId): ?int
    {
        $days = (int)$this->getValue('return_days', $storeId);

        return $days > 0 ? $days : null;
    }

    public function getReturnPolicyUrl(int $storeId): ?string
    {
        return $this->getUrl('return_policy_url', $storeId);
    }

    public function getPrivacyPolicyUrl(int $storeId): ?string
    {
        return $this->getUrl('privacy_policy_url', $storeId);
    }

    public function getTermsUrl(int $storeId): ?string
    {
        return $this->getUrl('terms_url', $storeId);
    }

    public function isReviewDataIncluded(int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_PREFIX . 'include_reviews',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Feed unit (g, kg, oz, lb) for the store's weight unit.
     */
    public function getWeightUnit(int $storeId): string
    {
        return $this->getGlobalValue(self::XML_PATH_WEIGHT_UNIT, $storeId) === 'kgs' ? 'kg' : 'lb';
    }

    private function getUrl(string $field, int $storeId): ?string
    {
        $url = $this->getValue($field, $storeId);

        return $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /**
     * @return string[]
     */
    private function getList(string $field, int $storeId): array
    {
        $value = $this->getValue($field, $storeId);

        return $value === null ? [] : array_values(
                array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '')
            );
    }

    private function getValue(string $field, int $storeId): ?string
    {
        return $this->getGlobalValue(self::XML_PATH_PREFIX . $field, $storeId);
    }

    private function getGlobalValue(string $path, int $storeId): ?string
    {
        $value = trim((string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId));

        return $value === '' ? null : $value;
    }
}
