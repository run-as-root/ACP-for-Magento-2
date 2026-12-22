<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\OrderPlacer;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentContext;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

final class OrderPlacerTest extends TestCase
{
    use StubsMagicMethods;

    private CartManagementInterface&MockObject $cartManagement;
    private OrderRepositoryInterface&MockObject $orderRepository;
    private HandlerInterface&MockObject $handler;
    private LoggerInterface&MockObject $logger;
    private PaymentContext $context;
    private OrderPlacer $orderPlacer;

    protected function setUp(): void
    {
        $this->cartManagement = $this->createMock(CartManagementInterface::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->handler = $this->createMock(HandlerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->context = new PaymentContext();
        $this->orderPlacer = new OrderPlacer(
            $this->cartManagement,
            $this->createMock(CartRepositoryInterface::class),
            $this->orderRepository,
            $this->context,
            new MinorUnits(),
            $this->logger
        );
    }

    public function test_only_the_quoted_total_is_approved_for_the_charge(): void
    {
        $this->cartManagement->expects($this->once())->method('placeOrder')->willReturnCallback(function (): int {
            $this->assertSame(5760, $this->context->getApprovedTotal());
            return 15;
        });
        $this->orderRepository->method('get')->with(15)->willReturn($this->createMock(Order::class));

        $this->orderPlacer->place($this->createQuote(57.6), $this->handler, ['token' => 'spt_1'], null);

        $this->assertNull($this->context->getApprovedTotal());
    }

    public function test_a_total_that_changes_while_placing_is_logged_and_nothing_is_refunded(): void
    {
        $this->cartManagement->method('placeOrder')->willThrowException(new OfferChangedException(__('changed')));
        $this->logger->expects($this->once())->method('warning');
        $this->handler->expects($this->never())->method('refund');

        $this->expectException(OfferChangedException::class);

        $this->orderPlacer->place($this->createQuote(57.6), $this->handler, ['token' => 'spt_1'], null);
    }

    private function createQuote(float $total): Quote&MockObject
    {
        $quote = $this->createMock(Quote::class);
        $this->stub($quote, 'getId', 7);
        $this->stub($quote, 'getGrandTotal', $total);
        $this->stub($quote, 'getQuoteCurrencyCode', 'EUR');
        $this->stub($quote, 'getPayment', $this->createMock(Payment::class));

        return $quote;
    }
}
