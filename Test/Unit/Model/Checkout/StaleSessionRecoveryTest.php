<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use Magento\Framework\DataObject;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\StaleSessionRecovery;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;

final class StaleSessionRecoveryTest extends TestCase
{
    private CheckoutSession&MockObject $resource;
    private Queue&MockObject $queue;

    protected function setUp(): void
    {
        $this->resource = $this->createMock(CheckoutSession::class);
        $this->queue = $this->createMock(Queue::class);
    }

    public function test_running_completion_is_left_alone(): void
    {
        $this->resource->expects($this->never())->method('transition');
        $this->resource->expects($this->never())->method('save');

        $this->recover($this->createSession(Session::STATUS_IN_PROGRESS, time() - 10), null);
    }

    public function test_open_session_is_left_alone(): void
    {
        $this->resource->expects($this->never())->method('transition');
        $this->resource->expects($this->never())->method('save');

        $this->recover($this->createSession(Session::STATUS_OPEN, time() - 3600), null);
    }

    public function test_dead_completion_without_order_is_reopened(): void
    {
        $session = $this->createSession(Session::STATUS_IN_PROGRESS, time() - 3600);
        $this->resource->expects($this->once())
            ->method('transition')
            ->with($session, [Session::STATUS_IN_PROGRESS], Session::STATUS_OPEN);
        $this->queue->expects($this->never())->method('enqueue');

        $this->recover($session, null);
    }

    public function test_dead_completion_with_order_is_completed(): void
    {
        $session = $this->createSession(Session::STATUS_IN_PROGRESS, time() - 3600);
        $this->resource->expects($this->once())->method('save')->with($session);
        $this->queue->expects($this->once())->method('enqueue')->with(1, 42, Queue::EVENT_ORDER_CREATE);

        $this->recover($session, 42);

        $this->assertSame(Session::STATUS_COMPLETED, $session->status);
        $this->assertSame(42, $session->orderId);
    }

    private function recover(Session $session, ?int $orderId): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn(new DataObject($orderId === null ? [] : ['id' => $orderId]));
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        (new StaleSessionRecovery($this->resource, $factory, $this->queue, $this->createMock(LoggerInterface::class)))
            ->recover($session);
    }

    private function createSession(string $status, int $updatedAt): Session
    {
        $session = new Session('cs_1', 1, $status, 7);
        $session->updatedAt = gmdate('Y-m-d H:i:s', $updatedAt);

        return $session;
    }
}
