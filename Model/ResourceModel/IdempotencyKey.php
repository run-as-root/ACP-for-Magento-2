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
use Magento\Framework\DB\Adapter\DuplicateException;

/**
 * Storage for idempotency keys and their responses.
 */
class IdempotencyKey
{
    private const TABLE = 'acp_idempotency_key';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Inserts the key. The primary key makes this atomic: only one request wins.
     */
    public function claim(string $scope, string $requestHash): bool
    {
        try {
            $this->resourceConnection->getConnection()->insert(
                $this->getTable(),
                ['key_hash' => $scope, 'request_hash' => $requestHash]
            );
        } catch (DuplicateException) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $scope): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->getTable())->where('key_hash = ?', $scope)
        );

        return $row ?: null;
    }

    public function complete(string $scope, int $status, string $body): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['http_status' => $status, 'response' => $body],
            ['key_hash = ?' => $scope]
        );
    }

    public function release(string $scope): void
    {
        $this->resourceConnection->getConnection()->delete($this->getTable(), ['key_hash = ?' => $scope]);
    }

    public function deleteOlderThan(int $seconds): int
    {
        return (int)$this->resourceConnection->getConnection()->delete(
            $this->getTable(),
            ['created_at < ?' => gmdate('Y-m-d H:i:s', time() - $seconds)]
        );
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
