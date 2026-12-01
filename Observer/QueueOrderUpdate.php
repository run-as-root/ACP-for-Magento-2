<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\Method\Acp;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession as SessionResource;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;

/**
 * Queues an order_update webhook when an order placed through the checkout API,
 * one of its shipments, tracking numbers or credit memos is saved.
 */
class QueueOrderUpdate implements ObserverInterface
{
    public function __construct(
        private readonly SessionResource $sessionResource,
        private readonly Queue $queue,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $order = $this->resolveOrder($observer);
            if ($order === null || !$order->getId() || $order->getPayment()?->getMethod() !== Acp::CODE) {
                return;
            }
            // While the order is being placed the session is not linked yet: order_create covers that.
            if ($this->sessionResource->loadByOrderId((int)$order->getId()) === null) {
                return;
            }
            $this->queue->enqueue((int)$order->getStoreId(), (int)$order->getId(), Queue::EVENT_ORDER_UPDATE);
        } catch (\Throwable $exception) {
            // A webhook must never get in the way of saving an order.
            $this->logger->error('ACP: could not queue order webhook', ['exception' => $exception]);
        }
    }

    private function resolveOrder(Observer $observer): ?Order
    {
        $event = $observer->getEvent();
        $order = $event->getData('order')
            ?? $event->getData('shipment')?->getOrder()
            ?? $event->getData('creditmemo')?->getOrder()
            ?? $event->getData('track')?->getShipment()?->getOrder();

        return $order instanceof Order ? $order : null;
    }
}
