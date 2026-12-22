<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Payment\Method;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\Method\Acp;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentContext;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentResult;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

final class AcpTest extends TestCase
{
    use StubsMagicMethods;

    private PaymentContext $context;
    private HandlerInterface&MockObject $handler;
    private Acp $method;

    protected function setUp(): void
    {
        $this->context = new PaymentContext();
        $this->handler = $this->createMock(HandlerInterface::class);
        $this->method = new Acp(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            $this->createMock(PaymentHelper::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(Logger::class),
            $this->context,
            new MinorUnits(),
            directory: $this->createMock(DirectoryHelper::class)
        );
    }

    public function test_the_approved_total_is_charged(): void
    {
        $this->context->start(7, $this->handler, ['token' => 'spt_1'], 5760);
        $this->handler->expects($this->once())->method('charge')->willReturn(new PaymentResult('pi_1', []));

        $this->method->capture($this->createPayment(57.6), 57.6);

        $this->assertSame('pi_1', $this->context->getChargedTransactionId());
    }

    public function test_another_total_is_not_charged(): void
    {
        $this->context->start(7, $this->handler, ['token' => 'spt_1'], 5760);
        $this->handler->expects($this->never())->method('charge');

        try {
            $this->method->capture($this->createPayment(64.0), 64.0);
            $this->fail('The changed total was charged.');
        } catch (OfferChangedException) {
            $this->assertNull($this->context->getChargedTransactionId());
        }
    }

    private function createPayment(float $total): Payment&MockObject
    {
        $order = $this->createMock(Order::class);
        $this->stub($order, 'getQuoteId', 7);
        $this->stub($order, 'getGrandTotal', $total);
        $this->stub($order, 'getOrderCurrencyCode', 'EUR');
        $payment = $this->createMock(Payment::class);
        $this->stub($payment, 'getOrder', $order);

        return $payment;
    }
}
