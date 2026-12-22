<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\Method\Acp;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentContext;

/**
 * Turns a quote into an order, charging the agent's payment credential on the way.
 */
class OrderPlacer
{
    public function __construct(
        private readonly CartManagementInterface $cartManagement,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly PaymentContext $paymentContext,
        private readonly MinorUnits $minorUnits,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array<string, mixed> $paymentData
     * @throws \RunAsRoot\AgenticCommerceProtocol\Exception\PaymentDeclinedException
     * @throws \RunAsRoot\AgenticCommerceProtocol\Exception\OfferChangedException
     */
    public function place(Quote $quote, HandlerInterface $handler, array $paymentData, ?string $orderNotes): Order
    {
        $quoteId = (int)$quote->getId();
        // Read before the payment method is set: saving the quote below collects the totals again.
        $approvedTotal = $this->minorUnits->fromAmount(
            $quote->getGrandTotal(),
            (string)$quote->getQuoteCurrencyCode()
        );
        $quote->setCheckoutMethod(CartManagementInterface::METHOD_GUEST);
        $quote->setCustomerIsGuest(true);
        $quote->getPayment()->setMethod(Acp::CODE);
        $quote->reserveOrderId();
        $this->quoteRepository->save($quote);

        $this->paymentContext->start($quoteId, $handler, $paymentData, $approvedTotal);
        try {
            $orderId = (int)$this->cartManagement->placeOrder($quoteId);
        } catch (OfferChangedException $exception) {
            // If this keeps happening, a module adds something to the order that it does not add to the quote.
            $this->logger->warning('ACP: nothing was charged. ' . $exception->getMessage(), ['quote_id' => $quoteId]);
            throw $exception;
        } catch (\Throwable $exception) {
            $this->refundOrphanedCharge($handler, (int)$quote->getStoreId(), $quoteId);
            throw $exception;
        } finally {
            $this->paymentContext->clear();
        }

        /** @var Order $order */
        $order = $this->orderRepository->get($orderId);
        if ($orderNotes !== null && $orderNotes !== '') {
            $order->addCommentToStatusHistory((string)__('Note from the buyer: %1', $orderNotes));
            $this->orderRepository->save($order);
        }

        return $order;
    }

    /**
     * The order failed after the money was taken (which rolls the order back): give the money back.
     */
    private function refundOrphanedCharge(HandlerInterface $handler, int $storeId, int $quoteId): void
    {
        $transactionId = $this->paymentContext->getChargedTransactionId();
        if ($transactionId === null) {
            return;
        }

        try {
            $handler->refund($transactionId, $storeId);
            $this->logger->error('ACP: order could not be saved after payment; the payment was refunded', [
                'quote_id' => $quoteId,
                'transaction_id' => $transactionId,
            ]);
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: order could not be saved after payment and the refund failed', [
                'quote_id' => $quoteId,
                'transaction_id' => $transactionId,
                'exception' => $exception,
            ]);
        }
    }
}
