<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Feed;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\DataObject;
use Magento\Framework\Pricing\Amount\AmountInterface;
use Magento\Framework\Pricing\Price\PriceInterface;
use Magento\Framework\Pricing\PriceInfo\Base as PriceInfo;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Exception\RowSkippedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data\FeedContext;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\Gtin;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\Money;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\PlainText;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Provider\CategoryPathProvider;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\RowBuilder;

final class RowBuilderTest extends TestCase
{
    private RowBuilder $rowBuilder;
    private CategoryPathProvider&MockObject $categoryPathProvider;

    protected function setUp(): void
    {
        $mediaConfig = $this->createMock(MediaConfig::class);
        $mediaConfig->method('getMediaUrl')->willReturnCallback(
            static fn (string $file) => 'https://example.com/media/catalog/product' . $file
        );
        $this->categoryPathProvider = $this->createMock(CategoryPathProvider::class);

        $this->rowBuilder = new RowBuilder(
            $mediaConfig,
            $this->categoryPathProvider,
            new Money(new \RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits()),
            new Gtin(),
            new PlainText()
        );
    }

    public function test_row_contains_the_required_fields_and_omits_unknown_values(): void
    {
        $product = $this->createProduct(['sku' => 'MUG-350', 'name' => 'Blue mug', 'image' => '/m/u/mug.jpg']);

        $row = $this->rowBuilder->build($product, $this->createContext());

        $this->assertSame(
            [
                'item_id' => 'MUG-350',
                'title' => 'Blue mug',
                'description' => 'Blue mug',
                'url' => 'https://example.com/mug-350.html',
                'brand' => 'Northline Home',
                'seller_name' => 'Northline Home',
                'image_url' => 'https://example.com/media/catalog/product/m/u/mug.jpg',
                'availability' => 'in_stock',
                'price' => '18.00 EUR',
                'target_countries' => ['DE', 'AT'],
                'store_country' => 'DE',
                'seller_url' => 'https://example.com/',
                'is_eligible_search' => true,
                'is_eligible_checkout' => false,
            ],
            $row
        );
    }

    public function test_optional_fields_are_added_when_known(): void
    {
        $this->categoryPathProvider->method('getDeepestPath')->with([4, 9], 1)->willReturn('Kitchen > Mugs');
        $product = $this->createProduct(
            [
                'sku' => 'MUG-350',
                'name' => 'Blue mug',
                'image' => '/m/u/mug.jpg',
                'description' => '<p>Holds <b>350 mL</b>.</p>',
                'manufacturer' => 'Northline',
                'ean' => '4006381333931',
                'mpn' => 'NL-350',
                'weight' => '0.3500',
            ],
            regularPrice: 18.0,
            finalPrice: 14.5,
            salable: false,
            categoryIds: [4, 9],
            galleryFiles: ['/m/u/mug.jpg', '/m/u/mug-side.jpg']
        );
        $context = $this->createContext(
            brandAttribute: 'manufacturer',
            gtinAttribute: 'ean',
            mpnAttribute: 'mpn',
            acceptsReturns: true,
            returnDays: 30,
            returnPolicyUrl: 'https://example.com/returns'
        );

        $row = $this->rowBuilder->build($product, $context, null, [], ['count' => 12, 'rating' => '4.50']);

        $this->assertSame('Holds 350 mL.', $row['description']);
        $this->assertSame('Northline', $row['brand']);
        $this->assertSame('out_of_stock', $row['availability']);
        $this->assertSame('18.00 EUR', $row['price']);
        $this->assertSame('14.50 EUR', $row['sale_price']);
        $this->assertSame('4006381333931', $row['gtin']);
        $this->assertSame('NL-350', $row['mpn']);
        $this->assertSame('Kitchen > Mugs', $row['product_category']);
        $this->assertSame('0.35', $row['weight']);
        $this->assertSame('kg', $row['item_weight_unit']);
        $this->assertSame(['https://example.com/media/catalog/product/m/u/mug-side.jpg'], $row['additional_image_urls']);
        $this->assertTrue($row['accepts_returns']);
        $this->assertSame(30, $row['return_deadline_in_days']);
        $this->assertSame('https://example.com/returns', $row['return_policy']);
        $this->assertSame(12, $row['review_count']);
        $this->assertSame('4.50', $row['star_rating']);
    }

    public function test_invalid_gtin_and_equal_sale_price_are_left_out(): void
    {
        $product = $this->createProduct(
            ['sku' => 'A', 'name' => 'A', 'image' => '/a.jpg', 'ean' => '1234'],
            regularPrice: 10.0,
            finalPrice: 10.0
        );

        $row = $this->rowBuilder->build($product, $this->createContext(gtinAttribute: 'ean'));

        $this->assertArrayNotHasKey('gtin', $row);
        $this->assertArrayNotHasKey('sale_price', $row);
    }

    public function test_variant_row_points_to_its_group_and_uses_the_parent_listing(): void
    {
        $parent = $this->createProduct(
            ['sku' => 'TRAIL', 'name' => 'Trail shoe', 'image' => '/t/r/trail.jpg', 'description' => 'Light shoe.'],
            url: 'https://example.com/trail.html',
            categoryIds: [7]
        );
        $variant = $this->createProduct(['sku' => 'TRAIL-BLK-10', 'name' => 'Trail shoe-Black-10'], regularPrice: 79.99);
        $this->categoryPathProvider->method('getDeepestPath')->with([7], 1)->willReturn('Shoes');

        $row = $this->rowBuilder->build(
            $variant,
            $this->createContext(),
            $parent,
            ['color' => 'Black', 'size' => '10']
        );

        $this->assertSame('TRAIL-BLK-10', $row['item_id']);
        $this->assertSame('TRAIL', $row['group_id']);
        $this->assertTrue($row['listing_has_variations']);
        $this->assertSame(['color' => 'Black', 'size' => '10'], $row['variant_dict']);
        $this->assertSame('Trail shoe', $row['title']);
        $this->assertSame('Light shoe.', $row['description']);
        $this->assertSame('https://example.com/trail.html', $row['url']);
        $this->assertSame('https://example.com/media/catalog/product/t/r/trail.jpg', $row['image_url']);
        $this->assertSame('79.99 EUR', $row['price']);
        $this->assertSame('Shoes', $row['product_category']);
    }

    public function test_checkout_eligibility_needs_checkout_policies_and_a_salable_product(): void
    {
        $data = ['sku' => 'A', 'name' => 'A', 'image' => '/a.jpg'];
        $ready = $this->createContext(
            checkoutEnabled: true,
            privacyPolicyUrl: 'https://example.com/privacy',
            termsUrl: 'https://example.com/terms'
        );

        $this->assertTrue($this->rowBuilder->build($this->createProduct($data), $ready)['is_eligible_checkout']);
        $this->assertFalse(
            $this->rowBuilder->build($this->createProduct($data, salable: false), $ready)['is_eligible_checkout']
        );
        $this->assertFalse(
            $this->rowBuilder->build($this->createProduct($data + ['acp_enable_checkout' => '0']), $ready)
            ['is_eligible_checkout']
        );
        $this->assertFalse(
            $this->rowBuilder->build($this->createProduct($data), $this->createContext(checkoutEnabled: true))
            ['is_eligible_checkout']
        );
    }

    /**
     * @dataProvider skippedProvider
     */
    #[DataProvider('skippedProvider')]
    public function test_products_the_feed_would_reject_are_skipped(array $data, float $price, string $reason): void
    {
        $this->expectException(RowSkippedException::class);
        $this->expectExceptionMessage($reason);

        $this->rowBuilder->build($this->createProduct($data, regularPrice: $price), $this->createContext());
    }

    public static function skippedProvider(): array
    {
        return [
            'no image' => [['sku' => 'A', 'name' => 'A'], 10.0, RowSkippedException::REASON_MISSING_IMAGE],
            'placeholder image' => [
                ['sku' => 'A', 'name' => 'A', 'image' => 'no_selection'],
                10.0,
                RowSkippedException::REASON_MISSING_IMAGE,
            ],
            'no price' => [
                ['sku' => 'A', 'name' => 'A', 'image' => '/a.jpg'],
                0.0,
                RowSkippedException::REASON_MISSING_PRICE,
            ],
            'no title' => [['sku' => 'A', 'image' => '/a.jpg'], 10.0, RowSkippedException::REASON_MISSING_TITLE],
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $categoryIds
     * @param string[] $galleryFiles
     */
    private function createProduct(
        array $data,
        float $regularPrice = 18.0,
        ?float $finalPrice = null,
        bool $salable = true,
        ?string $url = null,
        array $categoryIds = [],
        array $galleryFiles = []
    ): Product&MockObject {
        $priceInfo = $this->createMock(PriceInfo::class);
        $priceInfo->method('getPrice')->willReturnCallback(
            fn (string $code) => $this->createPrice($code === 'regular_price' ? $regularPrice : $finalPrice ?? $regularPrice)
        );

        $resource = $this->createMock(ProductResource::class);
        $resource->method('getAttribute')->willReturn(false);

        $gallery = array_map(
            static fn (string $file) => new DataObject(['file' => $file, 'media_type' => 'image']),
            $galleryFiles
        );

        $product = $this->createMock(Product::class);
        $product->method('getData')->willReturnCallback(static fn (string $key = '') => $data[$key] ?? null);
        $product->method('getName')->willReturn($data['name'] ?? null);
        $product->method('getSku')->willReturn($data['sku'] ?? null);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getProductUrl')->willReturn(
            $url ?? 'https://example.com/' . strtolower((string)($data['sku'] ?? 'product')) . '.html'
        );
        $product->method('getPriceInfo')->willReturn($priceInfo);
        $product->method('isSalable')->willReturn($salable);
        $product->method('getCategoryIds')->willReturn($categoryIds);
        $product->method('getMediaGalleryImages')->willReturn($gallery);
        $product->method('getResource')->willReturn($resource);

        return $product;
    }

    private function createPrice(float $value): PriceInterface
    {
        $amount = $this->createMock(AmountInterface::class);
        $amount->method('getValue')->willReturn($value);
        $price = $this->createMock(PriceInterface::class);
        $price->method('getAmount')->willReturn($amount);

        return $price;
    }

    private function createContext(
        ?string $brandAttribute = null,
        ?string $gtinAttribute = null,
        ?string $mpnAttribute = null,
        ?bool $acceptsReturns = null,
        ?int $returnDays = null,
        ?string $returnPolicyUrl = null,
        ?string $privacyPolicyUrl = null,
        ?string $termsUrl = null,
        bool $checkoutEnabled = false
    ): FeedContext {
        return new FeedContext(
            storeId: 1,
            currencyCode: 'EUR',
            sellerName: 'Northline Home',
            sellerUrl: 'https://example.com/',
            storeCountry: 'DE',
            targetCountries: ['DE', 'AT'],
            weightUnit: 'kg',
            brandAttribute: $brandAttribute,
            gtinAttribute: $gtinAttribute,
            mpnAttribute: $mpnAttribute,
            acceptsReturns: $acceptsReturns,
            returnDays: $returnDays,
            returnPolicyUrl: $returnPolicyUrl,
            privacyPolicyUrl: $privacyPolicyUrl,
            termsUrl: $termsUrl,
            checkoutEnabled: $checkoutEnabled
        );
    }
}
