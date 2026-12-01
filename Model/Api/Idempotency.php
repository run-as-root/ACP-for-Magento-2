<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Api;

use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\IdempotencyKey;

/**
 * Idempotency-Key handling for POST requests: replay, conflict and in-flight detection.
 */
class Idempotency
{
    /** Keys are kept for 24 hours, as the protocol requires at least. */
    public const RETENTION_SECONDS = 86400;
    /** An unfinished request older than this is considered dead and may be retried. */
    private const IN_FLIGHT_SECONDS = 120;
    private const RETRY_AFTER_SECONDS = 2;

    public function __construct(
        private readonly IdempotencyKey $resource
    ) {
    }

    public function scope(string $identity, string $endpoint, string $key): string
    {
        return hash('sha256', $identity . "\n" . $endpoint . "\n" . $key);
    }

    /**
     * Claims the key for a new request.
     *
     * @return array{status: int, body: string}|null the stored response when this is a replay
     * @throws ApiException
     */
    public function begin(string $scope, string $requestHash): ?array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if ($this->resource->claim($scope, $requestHash)) {
                return null;
            }
            $record = $this->resource->find($scope);
            if ($record === null) {
                continue;
            }
            $age = time() - (int)strtotime($record['created_at'] . ' UTC');
            $finished = $record['http_status'] !== null;
            if (($finished && $age > self::RETENTION_SECONDS) || (!$finished && $age > self::IN_FLIGHT_SECONDS)) {
                $this->resource->release($scope);
                continue;
            }
            if (!hash_equals((string)$record['request_hash'], $requestHash)) {
                throw new ApiException(
                    422,
                    'idempotency_conflict',
                    'Idempotency-Key has already been used with a different request body'
                );
            }
            if (!$finished) {
                break;
            }

            return ['status' => (int)$record['http_status'], 'body' => (string)$record['response']];
        }

        throw new ApiException(
            409,
            'idempotency_in_flight',
            'A request with this Idempotency-Key is currently being processed',
            null,
            ApiException::TYPE_INVALID_REQUEST,
            [],
            ['Retry-After' => (string)self::RETRY_AFTER_SECONDS]
        );
    }

    /**
     * Stores the response. Server errors and conflicts with another running request are not stored,
     * so a retry with the same key is processed again.
     */
    public function finish(string $scope, int $status, string $body): void
    {
        if ($status >= 500 || $status === 409) {
            $this->resource->release($scope);
            return;
        }
        $this->resource->complete($scope, $status, $body);
    }

    public function release(string $scope): void
    {
        $this->resource->release($scope);
    }
}
