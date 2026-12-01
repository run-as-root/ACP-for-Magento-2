<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Webhook;

use Magento\Framework\App\ResourceConnection;

/**
 * Order events waiting to be sent to the agent platform.
 */
class Queue
{
    public const EVENT_ORDER_CREATE = 'order_create';
    public const EVENT_ORDER_UPDATE = 'order_update';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    public const MAX_ATTEMPTS = 6;
    private const TABLE = 'acp_webhook_event';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Adds an event, unless the same one is already waiting for that order.
     */
    public function enqueue(int $storeId, int $orderId, string $type): void
    {
        $connection = $this->resourceConnection->getConnection();
        $waiting = $connection->fetchOne(
            $connection->select()->from($this->getTable(), ['event_id'])
                ->where('order_id = ?', $orderId)
                ->where('status = ?', self::STATUS_PENDING)
                ->where('attempts = 0')
                ->where('event_type IN (?)', $type === self::EVENT_ORDER_UPDATE
                    ? [self::EVENT_ORDER_CREATE, self::EVENT_ORDER_UPDATE]
                    : [$type])
                ->limit(1)
        );
        if ($waiting) {
            return;
        }

        $connection->insert($this->getTable(), [
            'store_id' => $storeId,
            'order_id' => $orderId,
            'event_type' => $type,
            'status' => self::STATUS_PENDING,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>> oldest first
     */
    public function fetchDue(int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchAll(
            $connection->select()->from($this->getTable())
                ->where('status = ?', self::STATUS_PENDING)
                ->where('next_attempt_at IS NULL OR next_attempt_at <= ?', gmdate('Y-m-d H:i:s'))
                ->order('event_id ASC')
                ->limit($limit)
        );
    }

    public function markSent(int $eventId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['status' => self::STATUS_SENT, 'sent_at' => gmdate('Y-m-d H:i:s'), 'last_error' => null],
            ['event_id = ?' => $eventId]
        );
    }

    /**
     * Schedules a retry with a growing delay, or gives up after MAX_ATTEMPTS.
     */
    public function markFailed(int $eventId, int $attempts, string $error): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            [
                'status' => $attempts >= self::MAX_ATTEMPTS ? self::STATUS_FAILED : self::STATUS_PENDING,
                'attempts' => $attempts,
                'last_error' => mb_substr($error, 0, 1000),
                'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 60 * (2 ** $attempts)),
            ],
            ['event_id = ?' => $eventId]
        );
    }

    public function deleteOlderThan(string $date): int
    {
        return (int)$this->resourceConnection->getConnection()->delete(
            $this->getTable(),
            ['created_at < ?' => $date, 'status != ?' => self::STATUS_PENDING]
        );
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
