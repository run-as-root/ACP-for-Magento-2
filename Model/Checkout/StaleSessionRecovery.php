<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession as SessionResource;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;

/**
 * Repairs sessions whose completion never finished, for example because the PHP process died.
 *
 * If the order exists, the session becomes completed. If not, it is opened again.
 */
class StaleSessionRecovery
{
    /** A completion that runs longer than this is considered dead. */
    private const STALE_AFTER_SECONDS = 300;

    public function __construct(
        private readonly SessionResource $sessionResource,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly Queue $webhookQueue,
        private readonly LoggerInterface $logger
    ) {
    }

    public function recover(Session $session): void
    {
        if ($session->status !== Session::STATUS_IN_PROGRESS
            || $session->updatedAt === null
            || time() - (int)strtotime($session->updatedAt . ' UTC') < self::STALE_AFTER_SECONDS
        ) {
            return;
        }

        $orderId = null;
        if ($session->quoteId !== null) {
            $orders = $this->orderCollectionFactory->create();
            $orders->addFieldToFilter('quote_id', $session->quoteId)->setPageSize(1);
            $orderId = $orders->getFirstItem()->getId();
        }

        if ($orderId === null) {
            $this->sessionResource->transition($session, [Session::STATUS_IN_PROGRESS], Session::STATUS_OPEN);
            $this->logger->warning('ACP: reopened a session whose completion never finished', [
                'session' => $session->publicId,
            ]);
            return;
        }

        $session->status = Session::STATUS_COMPLETED;
        $session->orderId = (int)$orderId;
        $this->sessionResource->save($session);
        $this->webhookQueue->enqueue($session->storeId, (int)$orderId, Queue::EVENT_ORDER_CREATE);
        $this->logger->warning('ACP: completed a session whose order was placed but never confirmed', [
            'session' => $session->publicId,
            'order_id' => $orderId,
        ]);
    }
}
