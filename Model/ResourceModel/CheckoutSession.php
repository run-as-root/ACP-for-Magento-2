<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;

/**
 * Storage for checkout sessions.
 */
class CheckoutSession
{
    private const TABLE = 'acp_checkout_session';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function save(Session $session): void
    {
        $connection = $this->resourceConnection->getConnection();
        $row = [
            'checkout_session_id' => $session->publicId,
            'store_id' => $session->storeId,
            'status' => $session->status,
            'quote_id' => $session->quoteId,
            'order_id' => $session->orderId,
            'session_data' => json_encode($session->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'expires_at' => $session->expiresAt,
            'last_webhook_hash' => $session->lastWebhookHash,
        ];

        if ($session->entityId === null) {
            $connection->insert($this->getTable(), $row);
            $session->entityId = (int)$connection->lastInsertId($this->getTable());
            return;
        }

        $connection->update($this->getTable(), $row, ['entity_id = ?' => $session->entityId]);
    }

    public function loadByPublicId(string $publicId): ?Session
    {
        return $this->loadBy('checkout_session_id', $publicId);
    }

    public function loadByOrderId(int $orderId): ?Session
    {
        return $this->loadBy('order_id', $orderId);
    }

    /**
     * Moves the session to another status, but only from one of the given statuses.
     * The single UPDATE makes this safe against concurrent requests.
     *
     * @param string[] $from
     */
    public function transition(Session $session, array $from, string $to): bool
    {
        $changed = $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['status' => $to],
            ['entity_id = ?' => $session->entityId, 'status IN (?)' => $from]
        );
        if ($changed === 1) {
            $session->status = $to;
        }

        return $changed === 1;
    }

    /**
     * Remembers the offer the agent is being shown. A no-op once the session is being completed:
     * a parallel read must neither approve a new total nor reset the status.
     */
    public function saveShownOffer(Session $session, string $offer): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['shown_offer' => $offer],
            ['entity_id = ?' => $session->entityId, 'status = ?' => Session::STATUS_OPEN]
        );
        $session->shownOffer = $offer;
    }

    /**
     * Deletes sessions that never became an order.
     */
    public function deleteAbandonedBefore(string $date): int
    {
        return (int)$this->resourceConnection->getConnection()->delete(
            $this->getTable(),
            ['updated_at < ?' => $date, 'status != ?' => Session::STATUS_COMPLETED]
        );
    }

    /**
     * Removes what the agent sent (buyer, address, notes) from sessions that became an order long ago.
     * The link between session and order stays, so webhooks keep working.
     */
    public function anonymizeCompletedBefore(string $date): int
    {
        return (int)$this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['session_data' => null],
            ['updated_at < ?' => $date, 'status = ?' => Session::STATUS_COMPLETED, 'session_data IS NOT NULL']
        );
    }

    private function loadBy(string $field, string|int $value): ?Session
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->getTable())->where($field . ' = ?', $value)
        );
        if (!$row) {
            return null;
        }

        $data = json_decode((string)$row['session_data'], true);

        return new Session(
            (string)$row['checkout_session_id'],
            (int)$row['store_id'],
            (string)$row['status'],
            $row['quote_id'] === null ? null : (int)$row['quote_id'],
            $row['order_id'] === null ? null : (int)$row['order_id'],
            is_array($data) ? $data : [],
            $row['expires_at'],
            $row['created_at'],
            $row['updated_at'],
            (int)$row['entity_id'],
            $row['last_webhook_hash'],
            $row['shown_offer']
        );
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
