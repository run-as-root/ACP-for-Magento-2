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
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Helper\Stock as StockHelper;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use RunAsRoot\AgenticCommerceProtocol\Exception\RowSkippedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data\FeedContext;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data\FeedResult;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Provider\ReviewSummaryProvider;

/**
 * Generates the product feed for ChatGPT: one row per purchasable item or variant.
 *
 * @see https://developers.openai.com/commerce/specs/file-upload/products
 */
class ProductFeedGenerator
{
    private const BATCH_SIZE = 200;
    private const TYPE_GROUPED = 'grouped';
    private const BASE_ATTRIBUTES = [
        'name',
        'description',
        'short_description',
        'image',
        'price',
        'special_price',
        'special_from_date',
        'special_to_date',
        'tax_class_id',
        'weight',
        'status',
        'visibility',
        'url_key',
        'price_type',
        'price_view',
        'color',
        'size',
        'material',
        'acp_enable_search',
        'acp_enable_checkout',
    ];

    public function __construct(
        private readonly CollectionFactory $productCollectionFactory,
        private readonly Config $config,
        private readonly FeedContextFactory $contextFactory,
        private readonly RowBuilder $rowBuilder,
        private readonly ReviewSummaryProvider $reviewSummaryProvider,
        private readonly Configurable $configurableType,
        private readonly Visibility $visibility,
        private readonly StockHelper $stockHelper,
        private readonly EavConfig $eavConfig,
        private readonly Emulation $emulation,
        private readonly State $appState
    ) {
    }

    /**
     * Build the feed of a store view and hand every row to $writeRow.
     *
     * @param callable(array<string, mixed>): void $writeRow
     * @throws LocalizedException
     */
    public function generate(int $storeId, callable $writeRow): FeedResult
    {
        // Prices, URLs and design need the frontend area, also when called from the CLI or cron
        return $this->appState->emulateAreaCode(
            Area::AREA_FRONTEND,
            fn (): FeedResult => $this->generateForStore($storeId, $writeRow)
        );
    }

    /**
     * @param callable(array<string, mixed>): void $writeRow
     * @throws LocalizedException
     */
    private function generateForStore(int $storeId, callable $writeRow): FeedResult
    {
        $result = new FeedResult();

        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $context = $this->contextFactory->create($storeId);
            $attributes = $this->getAttributesToSelect($context);
            $remaining = $this->config->getMaxProducts($storeId);
            $lastId = 0;

            while ($remaining > 0) {
                $products = $this->loadProducts($context, $attributes, $lastId, min(self::BATCH_SIZE, $remaining));
                if ($products === []) {
                    break;
                }
                $reviews = $this->config->isReviewDataIncluded($storeId)
                    ? $this->reviewSummaryProvider->getSummaries(array_keys($products), $storeId)
                    : [];

                foreach ($products as $productId => $product) {
                    $lastId = $productId;
                    $remaining--;
                    $this->exportProduct($product, $context, $attributes, $reviews[$productId] ?? null, $writeRow, $result);
                }
            }
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }

        return $result;
    }

    /**
     * @param string[] $attributes
     * @param array{count: int, rating: string}|null $reviewSummary
     * @param callable(array<string, mixed>): void $writeRow
     */
    private function exportProduct(
        Product $product,
        FeedContext $context,
        array $attributes,
        ?array $reviewSummary,
        callable $writeRow,
        FeedResult $result
    ): void {
        if ($this->isSearchDisabled($product)) {
            $result->addSkipped(RowSkippedException::REASON_SEARCH_DISABLED);
            return;
        }
        if ($product->getTypeId() === self::TYPE_GROUPED) {
            // A grouped product is not purchasable itself; its simple products have their own rows
            $result->addSkipped(RowSkippedException::REASON_UNSUPPORTED_TYPE);
            return;
        }

        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            $this->writeRow($product, $context, null, [], $reviewSummary, $writeRow, $result);
            return;
        }

        $variants = $this->loadVariants($product, $context, $attributes);
        if ($variants === []) {
            $result->addSkipped(RowSkippedException::REASON_NO_VARIANTS);
            return;
        }
        $optionAttributes = $this->getOptionAttributes($product);
        foreach ($variants as $variant) {
            $options = $this->getVariantOptions($variant, $optionAttributes);
            $this->writeRow($variant, $context, $product, $options, $reviewSummary, $writeRow, $result);
        }
    }

    /**
     * @param array<string, string> $variantOptions
     * @param array{count: int, rating: string}|null $reviewSummary
     * @param callable(array<string, mixed>): void $writeRow
     */
    private function writeRow(
        Product $product,
        FeedContext $context,
        ?Product $parent,
        array $variantOptions,
        ?array $reviewSummary,
        callable $writeRow,
        FeedResult $result
    ): void {
        try {
            $writeRow($this->rowBuilder->build($product, $context, $parent, $variantOptions, $reviewSummary));
            $result->addRow();
        } catch (RowSkippedException $exception) {
            $result->addSkipped($exception->getMessage());
        }
    }

    /**
     * Next batch of products that are enabled and visible in the store, keyed by ID.
     *
     * @param string[] $attributes
     * @return array<int, Product>
     */
    private function loadProducts(FeedContext $context, array $attributes, int $afterId, int $limit): array
    {
        $collection = $this->productCollectionFactory->create();
        $collection->setStoreId($context->storeId)
            ->addStoreFilter($context->storeId)
            ->addAttributeToSelect($attributes)
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->setVisibility($this->visibility->getVisibleInSiteIds())
            ->addUrlRewrite()
            ->addFieldToFilter('entity_id', ['gt' => $afterId])
            ->setOrder('entity_id', Collection::SORT_ORDER_ASC)
            ->setPageSize($limit)
            ->setCurPage(1);

        $categoryIds = $this->config->getCategoryIds($context->storeId);
        if ($categoryIds !== []) {
            $collection->addCategoriesFilter(['in' => $categoryIds]);
        }

        return $this->loadWithRelatedData($collection, true);
    }

    /**
     * Enabled simple products of a configurable product, keyed by ID.
     *
     * @param string[] $attributes
     * @return array<int, Product>
     */
    private function loadVariants(Product $configurable, FeedContext $context, array $attributes): array
    {
        $collection = $this->configurableType->getUsedProductCollection($configurable);
        $collection->setStoreId($context->storeId)
            ->addAttributeToSelect($attributes)
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->setOrder('entity_id', Collection::SORT_ORDER_ASC);

        foreach ($this->getOptionAttributes($configurable) as $attributeCode => $attribute) {
            $collection->addAttributeToSelect($attributeCode);
        }

        return $this->loadWithRelatedData($collection, false);
    }

    /**
     * @return array<int, Product>
     */
    private function loadWithRelatedData(Collection $collection, bool $withCategories): array
    {
        // Keep out-of-stock products (the feed has an availability for them), whatever the storefront shows.
        // The flag stops the frontend-only stock filter, so web, CLI and cron produce the same feed.
        $collection->setFlag('has_stock_status_filter', true);
        $collection->load();
        if ($collection->count() === 0) {
            return [];
        }
        if ($withCategories) {
            $collection->addCategoryIds();
        }
        $collection->addMediaGalleryData();
        $this->stockHelper->addStockStatusToProducts($collection);

        $products = [];
        foreach ($collection as $product) {
            $products[(int)$product->getId()] = $product;
        }

        return $products;
    }

    /**
     * Attributes that define the variants of a configurable product, by attribute code.
     *
     * @return array<string, \Magento\Eav\Model\Entity\Attribute\AbstractAttribute>
     */
    private function getOptionAttributes(Product $configurable): array
    {
        $attributes = [];
        foreach ($this->configurableType->getConfigurableAttributes($configurable) as $configurableAttribute) {
            $attribute = $configurableAttribute->getProductAttribute();
            if ($attribute && $attribute->getAttributeCode()) {
                $attributes[(string)$attribute->getAttributeCode()] = $attribute;
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, \Magento\Eav\Model\Entity\Attribute\AbstractAttribute> $optionAttributes
     * @return array<string, string>
     */
    private function getVariantOptions(Product $variant, array $optionAttributes): array
    {
        $options = [];
        foreach ($optionAttributes as $attributeCode => $attribute) {
            $value = $variant->getData($attributeCode);
            if ($value === null || $value === '') {
                continue;
            }
            $label = $attribute->usesSource() ? $attribute->getSource()->getOptionText($value) : $value;
            $label = is_array($label) ? implode(', ', $label) : trim((string)$label);
            if ($label !== '') {
                $options[$attributeCode] = $label;
            }
        }

        return $options;
    }

    /**
     * Attribute codes to load, limited to the ones that exist in this installation.
     *
     * @return string[]
     */
    private function getAttributesToSelect(FeedContext $context): array
    {
        $codes = array_filter(array_merge(
            self::BASE_ATTRIBUTES,
            [$context->brandAttribute, $context->gtinAttribute, $context->mpnAttribute]
        ));

        $existing = [];
        foreach (array_unique($codes) as $code) {
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
            if ($attribute && $attribute->getId()) {
                $existing[] = $code;
            }
        }

        return $existing;
    }

    private function isSearchDisabled(Product $product): bool
    {
        $value = $product->getData('acp_enable_search');

        return $value !== null && $value !== '' && (int)$value === 0;
    }
}
