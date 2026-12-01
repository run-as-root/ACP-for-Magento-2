<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Response;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;
use RunAsRoot\AgenticCommerceProtocol\Model\Response\LineItemBuilder;

final class LineItemBuilderTest extends TestCase
{
    use StubsMagicMethods;

    private LineItemBuilder $lineItemBuilder;

    protected function setUp(): void
    {
        $this->lineItemBuilder = new LineItemBuilder();
    }

    public function test_build_converts_dollars_to_cents(): void
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');

        $item = $this->createMock(QuoteItem::class);
        $this->stub($item, 'getId', 123);
        $this->stub($item, 'getName', 'Test Product');
        $this->stub($item, 'getSku', 'TEST-SKU');
        $this->stub($item, 'getQty', 2);
        $this->stub($item, 'getPrice', 50.00); // $50.00
        $this->stub($item, 'getDiscountAmount', 5.00); // $5.00 discount
        $this->stub($item, 'getTaxAmount', 8.50); // $8.50 tax
        $this->stub($item, 'getRowTotalInclTax', 103.50); // $103.50 total

        $this->stub($quote, 'getAllVisibleItems', [$item]);

        $result = $this->lineItemBuilder->build($quote);

        $this->assertCount(1, $result);
        $lineItem = $result[0];

        // Critical: Verify cents conversion (integers, not floats)
        $this->assertSame(10000, $lineItem['base_amount']['amount']); // $100.00 (2 * $50) = 10000 cents
        $this->assertSame(500, $lineItem['discount_amount']['amount']); // $5.00 = 500 cents
        $this->assertSame(850, $lineItem['tax_amount']['amount']); // $8.50 = 850 cents
        $this->assertSame(10350, $lineItem['total_amount']['amount']); // $103.50 = 10350 cents

        // Verify amounts are integers (not floats)
        $this->assertIsInt($lineItem['base_amount']['amount']);
        $this->assertIsInt($lineItem['discount_amount']['amount']);
        $this->assertIsInt($lineItem['tax_amount']['amount']);
        $this->assertIsInt($lineItem['total_amount']['amount']);
    }

    public function test_build_includes_all_required_fields(): void
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'EUR');

        $item = $this->createMock(QuoteItem::class);
        $this->stub($item, 'getId', 456);
        $this->stub($item, 'getName', 'Another Product');
        $this->stub($item, 'getSku', 'SKU-789');
        $this->stub($item, 'getQty', 1);
        $this->stub($item, 'getPrice', 25.99);
        $this->stub($item, 'getDiscountAmount', 0.00);
        $this->stub($item, 'getTaxAmount', 5.20);
        $this->stub($item, 'getRowTotalInclTax', 31.19);

        $this->stub($quote, 'getAllVisibleItems', [$item]);

        $result = $this->lineItemBuilder->build($quote);
        $lineItem = $result[0];

        // Verify all ACP-required fields present
        $this->assertArrayHasKey('item_id', $lineItem);
        $this->assertArrayHasKey('product_title', $lineItem);
        $this->assertArrayHasKey('sku', $lineItem);
        $this->assertArrayHasKey('quantity', $lineItem);
        $this->assertArrayHasKey('base_amount', $lineItem);
        $this->assertArrayHasKey('discount_amount', $lineItem);
        $this->assertArrayHasKey('tax_amount', $lineItem);
        $this->assertArrayHasKey('total_amount', $lineItem);

        // Verify amount structure
        $this->assertArrayHasKey('amount', $lineItem['base_amount']);
        $this->assertArrayHasKey('currency', $lineItem['base_amount']);
        $this->assertEquals('EUR', $lineItem['base_amount']['currency']);
    }

    public function test_build_generates_stable_item_ids(): void
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');

        $item1 = $this->createMock(QuoteItem::class);
        $this->stub($item1, 'getId', 789);
        $this->stub($item1, 'getName', 'Product 1');
        $this->stub($item1, 'getSku', 'SKU-1');
        $this->stub($item1, 'getQty', 1);
        $this->stub($item1, 'getPrice', 10.00);
        $this->stub($item1, 'getDiscountAmount', 0.00);
        $this->stub($item1, 'getTaxAmount', 0.00);
        $this->stub($item1, 'getRowTotalInclTax', 10.00);

        $this->stub($quote, 'getAllVisibleItems', [$item1]);

        $result = $this->lineItemBuilder->build($quote);

        // Item ID should be based on quote item ID
        $this->assertEquals('item_789', $result[0]['item_id']);
    }

    public function test_build_handles_multiple_items(): void
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');

        $item1 = $this->createMock(QuoteItem::class);
        $this->stub($item1, 'getId', 1);
        $this->stub($item1, 'getName', 'Product 1');
        $this->stub($item1, 'getSku', 'SKU-1');
        $this->stub($item1, 'getQty', 1);
        $this->stub($item1, 'getPrice', 10.00);
        $this->stub($item1, 'getDiscountAmount', 0.00);
        $this->stub($item1, 'getTaxAmount', 0.00);
        $this->stub($item1, 'getRowTotalInclTax', 10.00);

        $item2 = $this->createMock(QuoteItem::class);
        $this->stub($item2, 'getId', 2);
        $this->stub($item2, 'getName', 'Product 2');
        $this->stub($item2, 'getSku', 'SKU-2');
        $this->stub($item2, 'getQty', 3);
        $this->stub($item2, 'getPrice', 20.00);
        $this->stub($item2, 'getDiscountAmount', 5.00);
        $this->stub($item2, 'getTaxAmount', 3.50);
        $this->stub($item2, 'getRowTotalInclTax', 58.50);

        $this->stub($quote, 'getAllVisibleItems', [$item1, $item2]);

        $result = $this->lineItemBuilder->build($quote);

        $this->assertCount(2, $result);
        $this->assertEquals('SKU-1', $result[0]['sku']);
        $this->assertEquals('SKU-2', $result[1]['sku']);
        $this->assertSame(1000, $result[0]['total_amount']['amount']); // $10.00
        $this->assertSame(5850, $result[1]['total_amount']['amount']); // $58.50
    }

    public function test_build_rounds_correctly_to_nearest_cent(): void
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getQuoteCurrencyCode', 'USD');

        $item = $this->createMock(QuoteItem::class);
        $this->stub($item, 'getId', 1);
        $this->stub($item, 'getName', 'Fractional Product');
        $this->stub($item, 'getSku', 'FRAC-SKU');
        $this->stub($item, 'getQty', 3);
        $this->stub($item, 'getPrice', 33.333); // $33.333 each
        $this->stub($item, 'getDiscountAmount', 0.00);
        $this->stub($item, 'getTaxAmount', 2.225); // $2.225
        $this->stub($item, 'getRowTotalInclTax', 102.225);

        $this->stub($quote, 'getAllVisibleItems', [$item]);

        $result = $this->lineItemBuilder->build($quote);

        // Should round $99.999 -> 10000 cents, $2.225 -> 223 cents, $102.225 -> 10223 cents
        $this->assertSame(10000, $result[0]['base_amount']['amount']);
        $this->assertSame(223, $result[0]['tax_amount']['amount']);
        $this->assertSame(10223, $result[0]['total_amount']['amount']);
    }
}
