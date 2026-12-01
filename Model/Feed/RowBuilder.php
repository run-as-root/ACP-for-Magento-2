<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use RunAsRoot\AgenticCommerceProtocol\Exception\RowSkippedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data\FeedContext;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\Gtin;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\Money;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\PlainText;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Provider\CategoryPathProvider;

/**
 * Maps one purchasable product to one row of the OpenAI product feed.
 *
 * Values that are unknown are left out: the feed treats placeholders as errors.
 *
 * @see https://developers.openai.com/commerce/specs/file-upload/products
 */
class RowBuilder
{
    private const MAX_TITLE_LENGTH = 150;
    private const MAX_DESCRIPTION_LENGTH = 5000;
    private const NO_IMAGE = 'no_selection';
    private const DESCRIPTIVE_ATTRIBUTES = ['color', 'size', 'material'];
    private const TYPE_BUNDLE = 'bundle';

    public function __construct(
        private readonly MediaConfig $mediaConfig,
        private readonly CategoryPathProvider $categoryPathProvider,
        private readonly Money $money,
        private readonly Gtin $gtin,
        private readonly PlainText $plainText
    ) {
    }

    /**
     * @param Product $product the purchasable item
     * @param Product|null $parent the configurable product when $product is one of its variants
     * @param array<string, string> $variantOptions option values that identify the variant, by attribute code
     * @param array{count: int, rating: string}|null $reviewSummary
     * @return array<string, mixed>
     * @throws RowSkippedException
     */
    public function build(
        Product $product,
        FeedContext $context,
        ?Product $parent = null,
        array $variantOptions = [],
        ?array $reviewSummary = null
    ): array {
        $listing = $parent ?? $product;

        $title = $this->plainText->clean((string)$listing->getName(), self::MAX_TITLE_LENGTH);
        if ($title === '') {
            throw new RowSkippedException(RowSkippedException::REASON_MISSING_TITLE);
        }

        $imageFile = $this->getImageFile($product) ?? $this->getImageFile($listing);
        if ($imageFile === null) {
            throw new RowSkippedException(RowSkippedException::REASON_MISSING_IMAGE);
        }

        [$regularPrice, $finalPrice] = $this->getPrices($product);
        if ($regularPrice <= 0) {
            throw new RowSkippedException(RowSkippedException::REASON_MISSING_PRICE);
        }

        $isSalable = (bool)$product->isSalable();
        $row = [
            'item_id' => (string)$product->getSku(),
            'title' => $title,
            'description' => $this->getDescription($product, $listing) ?: $title,
            'url' => (string)$listing->getProductUrl(),
            'brand' => $this->getBrand($product, $listing, $context),
            'seller_name' => $context->sellerName,
            'image_url' => $this->mediaConfig->getMediaUrl($imageFile),
            'availability' => $isSalable ? 'in_stock' : 'out_of_stock',
            'price' => $this->money->format($regularPrice, $context->currencyCode),
            'target_countries' => $context->targetCountries,
            'store_country' => $context->storeCountry,
        ];

        if ($finalPrice > 0 && round($finalPrice, 4) < round($regularPrice, 4)) {
            $row['sale_price'] = $this->money->format($finalPrice, $context->currencyCode);
        }

        if ($parent !== null) {
            $row['group_id'] = (string)$parent->getSku();
            $row['listing_has_variations'] = true;
            if ($variantOptions !== []) {
                $row['variant_dict'] = $variantOptions;
            }
        }

        $row += $this->getIdentifiers($product, $context);
        $row += $this->getDescriptiveFields($product, $listing, $context, $imageFile);
        $row += $this->getMerchantFields($context);

        if ($reviewSummary !== null && $reviewSummary['count'] > 0) {
            $row['review_count'] = $reviewSummary['count'];
            $row['star_rating'] = $reviewSummary['rating'];
        }

        return $row + $this->getEligibility($product, $listing, $context, $isSalable);
    }

    /**
     * @return array{0: float, 1: float} regular and final price as shown in the store
     */
    private function getPrices(Product $product): array
    {
        $priceInfo = $product->getPriceInfo();
        $amounts = [];
        foreach (['regular_price', 'final_price'] as $priceCode) {
            $price = $priceInfo->getPrice($priceCode);
            // A bundle has no single price: use the lowest price it can be bought for
            $amount = $product->getTypeId() === self::TYPE_BUNDLE && method_exists($price, 'getMinimalPrice')
                ? $price->getMinimalPrice()
                : $price->getAmount();
            $amounts[] = (float)$amount->getValue();
        }

        return $amounts;
    }

    private function getImageFile(Product $product): ?string
    {
        $file = (string)$product->getData('image');

        return $file === '' || $file === self::NO_IMAGE ? null : $file;
    }

    private function getDescription(Product $product, Product $listing): string
    {
        foreach ([$product, $listing] as $source) {
            foreach (['description', 'short_description'] as $attribute) {
                $text = $this->plainText->clean((string)$source->getData($attribute), self::MAX_DESCRIPTION_LENGTH);
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    private function getBrand(Product $product, Product $listing, FeedContext $context): string
    {
        return $this->getAttributeText($product, $context->brandAttribute)
            ?? $this->getAttributeText($listing, $context->brandAttribute)
            ?? $context->defaultBrand
            ?? $context->sellerName;
    }

    /**
     * @return array<string, string>
     */
    private function getIdentifiers(Product $product, FeedContext $context): array
    {
        $fields = [];
        $gtin = $this->gtin->normalize($this->getAttributeText($product, $context->gtinAttribute));
        if ($gtin !== null) {
            $fields['gtin'] = $gtin;
        }
        $mpn = $this->getAttributeText($product, $context->mpnAttribute);
        if ($mpn !== null) {
            $fields['mpn'] = $mpn;
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function getDescriptiveFields(
        Product $product,
        Product $listing,
        FeedContext $context,
        string $mainImageFile
    ): array {
        $fields = [];

        $categoryIds = array_map('intval', (array)$listing->getCategoryIds());
        $categoryPath = $this->categoryPathProvider->getDeepestPath($categoryIds, $context->storeId);
        if ($categoryPath !== null) {
            $fields['product_category'] = $categoryPath;
        }

        foreach (self::DESCRIPTIVE_ATTRIBUTES as $attributeCode) {
            $value = $this->getAttributeText($product, $attributeCode);
            if ($value !== null) {
                $fields[$attributeCode] = $value;
            }
        }

        $weight = (float)$product->getData('weight');
        if ($weight > 0) {
            $fields['weight'] = rtrim(rtrim(number_format($weight, 4, '.', ''), '0'), '.');
            $fields['item_weight_unit'] = $context->weightUnit;
        }

        $additionalImages = $this->getAdditionalImageUrls($product, $mainImageFile)
            ?: ($product === $listing ? [] : $this->getAdditionalImageUrls($listing, $mainImageFile));
        if ($additionalImages !== []) {
            $fields['additional_image_urls'] = $additionalImages;
        }

        return $fields;
    }

    /**
     * @return string[]
     */
    private function getAdditionalImageUrls(Product $product, string $mainImageFile): array
    {
        $urls = [];
        $images = $product->getMediaGalleryImages();
        if (!is_iterable($images)) {
            return [];
        }
        foreach ($images as $image) {
            $file = (string)$image->getData('file');
            $mediaType = (string)($image->getData('media_type') ?: 'image');
            if ($file === '' || $file === $mainImageFile || $mediaType !== 'image') {
                continue;
            }
            $urls[] = $this->mediaConfig->getMediaUrl($file);
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return array<string, mixed>
     */
    private function getMerchantFields(FeedContext $context): array
    {
        $fields = ['seller_url' => $context->sellerUrl];

        if ($context->acceptsReturns !== null) {
            $fields['accepts_returns'] = $context->acceptsReturns;
            if ($context->acceptsReturns && $context->returnDays !== null) {
                $fields['return_deadline_in_days'] = $context->returnDays;
            }
        }
        if ($context->returnPolicyUrl !== null) {
            $fields['return_policy'] = $context->returnPolicyUrl;
        }
        if ($context->privacyPolicyUrl !== null) {
            $fields['seller_privacy_policy'] = $context->privacyPolicyUrl;
        }
        if ($context->termsUrl !== null) {
            $fields['seller_tos'] = $context->termsUrl;
        }

        return $fields;
    }

    /**
     * @return array<string, bool>
     */
    private function getEligibility(Product $product, Product $listing, FeedContext $context, bool $isSalable): array
    {
        $checkout = $context->checkoutEnabled
            && $context->privacyPolicyUrl !== null
            && $context->termsUrl !== null
            && $isSalable
            && !$this->isFlagDisabled($product, 'acp_enable_checkout')
            && !$this->isFlagDisabled($listing, 'acp_enable_checkout');

        return ['is_eligible_search' => true, 'is_eligible_checkout' => $checkout];
    }

    private function isFlagDisabled(Product $product, string $attributeCode): bool
    {
        $value = $product->getData($attributeCode);

        return $value !== null && $value !== '' && (int)$value === 0;
    }

    /**
     * Value of an attribute as text: the option label for select attributes, the raw value otherwise.
     */
    private function getAttributeText(Product $product, ?string $attributeCode): ?string
    {
        if ($attributeCode === null || $attributeCode === '') {
            return null;
        }
        $value = $product->getData($attributeCode);
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        $attribute = $product->getResource()->getAttribute($attributeCode);
        if ($attribute && $attribute->usesSource()) {
            $value = $attribute->getSource()->getOptionText($value);
            if (is_array($value)) {
                $value = implode(', ', array_filter(array_map('strval', $value), static fn (string $v): bool => $v !== ''));
            }
        }

        $text = trim((string)$value);

        return $text === '' ? null : $text;
    }
}
