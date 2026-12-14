<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\ConfigurationMismatchException;
use Magento\Store\Model\ScopeInterface;

/**
 * Checkout API settings, read for a specific store view.
 */
class Config
{
    /** Protocol version this module implements. */
    public const API_VERSION = '2026-04-17';
    /** Versions whose requests are accepted. 2026-01-30 has the same request and response shapes. */
    public const SUPPORTED_VERSIONS = ['2026-01-30', '2026-04-17'];

    private const DEFAULT_SESSION_LIFETIME_HOURS = 24;
    private const DEFAULT_RETENTION_DAYS = 30;
    private const DEFAULT_TIMESTAMP_TOLERANCE = 300;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(int $storeId): bool
    {
        return $this->isSetFlag('acp/general/enabled', $storeId);
    }

    public function isMcpEnabled(int $storeId): bool
    {
        return $this->isEnabled($storeId) && $this->isSetFlag('acp/general/mcp_enabled', $storeId);
    }

    public function getApiKey(int $storeId): ?string
    {
        return $this->getValue('acp/general/api_key', $storeId);
    }

    public function getSessionLifetimeHours(int $storeId): int
    {
        return (int)$this->getValue('acp/general/session_lifetime_hours', $storeId)
            ?: self::DEFAULT_SESSION_LIFETIME_HOURS;
    }

    public function getRetentionDays(): int
    {
        return (int)$this->scopeConfig->getValue('acp/general/session_retention_days')
            ?: self::DEFAULT_RETENTION_DAYS;
    }

    public function isSignatureRequired(int $storeId): bool
    {
        return $this->isSetFlag('acp/security/signature_validation_enabled', $storeId);
    }

    public function getSignatureSecret(int $storeId): ?string
    {
        return $this->getValue('acp/security/signature_secret', $storeId);
    }

    public function getTimestampTolerance(int $storeId): int
    {
        return (int)$this->getValue('acp/security/timestamp_tolerance', $storeId)
            ?: self::DEFAULT_TIMESTAMP_TOLERANCE;
    }

    public function isWebhookEnabled(int $storeId): bool
    {
        return $this->isSetFlag('acp/webhooks/enabled', $storeId)
            && $this->getWebhookUrl($storeId) !== null
            && $this->getWebhookSecret($storeId) !== null;
    }

    public function getWebhookUrl(int $storeId): ?string
    {
        $path = 'acp/webhooks/endpoint_url';
        $url = $this->getValue($path, $storeId);

        return $url === null ? null : $this->requireHttps($url, $path);
    }

    public function getWebhookSecret(int $storeId): ?string
    {
        return $this->getValue('acp/webhooks/signing_secret', $storeId);
    }

    public function isStripeEnabled(int $storeId): bool
    {
        return $this->isSetFlag('acp/stripe/active', $storeId) && $this->getStripeSecretKey($storeId) !== null;
    }

    public function getStripeSecretKey(int $storeId): ?string
    {
        return $this->getValue('acp/stripe/secret_key', $storeId);
    }

    public function getStripeAccountId(int $storeId): ?string
    {
        return $this->getValue('acp/stripe/account_id', $storeId);
    }

    public function getStripeApiVersion(int $storeId): string
    {
        return (string)$this->getValue('acp/stripe/api_version', $storeId);
    }

    /**
     * Not in the admin: only settable in env.php or config.php, for testing against a stub.
     */
    public function getStripeApiBase(int $storeId): string
    {
        $path = 'acp/stripe/api_base';
        $base = $this->getValue($path, $storeId) ?? 'https://api.stripe.com';

        return rtrim($this->requireHttps($base, $path), '/');
    }

    private function requireHttps(string $url, string $path): string
    {
        if (stripos($url, 'https://') !== 0 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ConfigurationMismatchException(__('Configure a valid HTTPS URL for %1.', $path));
        }

        return $url;
    }

    /**
     * @return string[]
     */
    public function getStripeAcceptedBrands(int $storeId): array
    {
        $brands = array_filter(array_map('trim', explode(',', (string)$this->getValue('acp/stripe/brands', $storeId))));

        return array_values($brands);
    }

    public function isGuestCheckoutAllowed(int $storeId): bool
    {
        return $this->isSetFlag('checkout/options/guest_checkout', $storeId);
    }

    public function isTelephoneRequired(int $storeId): bool
    {
        return $this->getValue('customer/address/telephone_show', $storeId) === 'req';
    }

    private function isSetFlag(string $path, int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    private function getValue(string $path, int $storeId): ?string
    {
        $value = trim((string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId));

        return $value === '' ? null : $value;
    }
}
