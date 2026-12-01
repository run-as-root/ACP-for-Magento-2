<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data;

/**
 * Store-level values that are the same on every row of a feed.
 */
class FeedContext
{
    /**
     * @param string[] $targetCountries
     */
    public function __construct(
        public readonly int $storeId,
        public readonly string $currencyCode,
        public readonly string $sellerName,
        public readonly string $sellerUrl,
        public readonly string $storeCountry,
        public readonly array $targetCountries,
        public readonly string $weightUnit,
        public readonly ?string $brandAttribute = null,
        public readonly ?string $defaultBrand = null,
        public readonly ?string $gtinAttribute = null,
        public readonly ?string $mpnAttribute = null,
        public readonly ?bool $acceptsReturns = null,
        public readonly ?int $returnDays = null,
        public readonly ?string $returnPolicyUrl = null,
        public readonly ?string $privacyPolicyUrl = null,
        public readonly ?string $termsUrl = null,
        public readonly bool $checkoutEnabled = false
    ) {
    }
}
