<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data\FeedContext;

/**
 * Collects the store-level values every feed row needs and checks the required ones are set.
 */
class FeedContextFactory
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @throws LocalizedException when a value the feed requires on every row is not configured
     */
    public function create(int $storeId): FeedContext
    {
        $store = $this->storeManager->getStore($storeId);

        $sellerName = $this->config->getSellerName($storeId) ?? trim((string)$store->getFrontendName());
        if ($sellerName === '') {
            throw new LocalizedException(
                __('The product feed needs a seller name. Set it in Stores > Configuration > Agentic Commerce Protocol.')
            );
        }

        $storeCountry = $this->config->getStoreCountry($storeId);
        $targetCountries = $this->config->getTargetCountries($storeId);
        if ($storeCountry === null || $targetCountries === []) {
            throw new LocalizedException(
                __('The product feed needs a store country and at least one target country.')
            );
        }

        return new FeedContext(
            storeId: $storeId,
            currencyCode: (string)$store->getCurrentCurrencyCode(),
            sellerName: $sellerName,
            sellerUrl: (string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK),
            storeCountry: $storeCountry,
            targetCountries: $targetCountries,
            weightUnit: $this->config->getWeightUnit($storeId),
            brandAttribute: $this->config->getBrandAttribute($storeId),
            defaultBrand: $this->config->getDefaultBrand($storeId),
            gtinAttribute: $this->config->getGtinAttribute($storeId),
            mpnAttribute: $this->config->getMpnAttribute($storeId),
            acceptsReturns: $this->config->getAcceptsReturns($storeId),
            returnDays: $this->config->getReturnDays($storeId),
            returnPolicyUrl: $this->config->getReturnPolicyUrl($storeId),
            privacyPolicyUrl: $this->config->getPrivacyPolicyUrl($storeId),
            termsUrl: $this->config->getTermsUrl($storeId),
            checkoutEnabled: $this->config->isCheckoutEnabled($storeId)
        );
    }
}
