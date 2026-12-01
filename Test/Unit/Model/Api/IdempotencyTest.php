<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Api;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Idempotency;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\IdempotencyKey;

final class IdempotencyTest extends TestCase
{
    private IdempotencyKey&MockObject $resource;
    private Idempotency $idempotency;

    protected function setUp(): void
    {
        $this->resource = $this->createMock(IdempotencyKey::class);
        $this->idempotency = new Idempotency($this->resource);
    }

    public function test_scope_depends_on_caller_endpoint_and_key(): void
    {
        $scope = $this->idempotency->scope('caller', 'checkout_sessions//', 'key');

        $this->assertSame($scope, $this->idempotency->scope('caller', 'checkout_sessions//', 'key'));
        $this->assertNotSame($scope, $this->idempotency->scope('other', 'checkout_sessions//', 'key'));
        $this->assertNotSame($scope, $this->idempotency->scope('caller', 'checkout_sessions/cs_1/', 'key'));
        $this->assertNotSame($scope, $this->idempotency->scope('caller', 'checkout_sessions//', 'key2'));
    }

    public function test_new_key_is_claimed(): void
    {
        $this->resource->expects($this->once())->method('claim')->with('scope', 'hash')->willReturn(true);

        $this->assertNull($this->idempotency->begin('scope', 'hash'));
    }

    public function test_same_key_and_body_replays_the_stored_response(): void
    {
        $this->resource->method('claim')->willReturn(false);
        $this->resource->method('find')->willReturn($this->record('hash', 201, '{"id":"cs_1"}'));

        $this->assertSame(['status' => 201, 'body' => '{"id":"cs_1"}'], $this->idempotency->begin('scope', 'hash'));
    }

    public function test_same_key_with_another_body_is_a_conflict(): void
    {
        $this->resource->method('claim')->willReturn(false);
        $this->resource->method('find')->willReturn($this->record('hash', 201, '{}'));

        $exception = $this->catch(fn () => $this->idempotency->begin('scope', 'other'));

        $this->assertSame(422, $exception->getHttpStatus());
        $this->assertSame('idempotency_conflict', $exception->getErrorCode());
    }

    public function test_unfinished_request_is_in_flight(): void
    {
        $this->resource->method('claim')->willReturn(false);
        $this->resource->method('find')->willReturn($this->record('hash', null, null));

        $exception = $this->catch(fn () => $this->idempotency->begin('scope', 'hash'));

        $this->assertSame(409, $exception->getHttpStatus());
        $this->assertSame('idempotency_in_flight', $exception->getErrorCode());
        $this->assertArrayHasKey('Retry-After', $exception->getHeaders());
    }

    public function test_dead_unfinished_request_is_taken_over(): void
    {
        $this->resource->method('claim')->willReturnOnConsecutiveCalls(false, true);
        $this->resource->method('find')->willReturn($this->record('hash', null, null, time() - 600));
        $this->resource->expects($this->once())->method('release')->with('scope');

        $this->assertNull($this->idempotency->begin('scope', 'hash'));
    }

    public function test_expired_key_counts_as_new(): void
    {
        $this->resource->method('claim')->willReturnOnConsecutiveCalls(false, true);
        $this->resource->method('find')->willReturn($this->record('other', 200, '{}', time() - 90000));
        $this->resource->expects($this->once())->method('release')->with('scope');

        $this->assertNull($this->idempotency->begin('scope', 'hash'));
    }

    public function test_client_errors_are_stored(): void
    {
        $this->resource->expects($this->once())->method('complete')->with('scope', 400, '{"type":"invalid_request"}');
        $this->resource->expects($this->never())->method('release');

        $this->idempotency->finish('scope', 400, '{"type":"invalid_request"}');
    }

    public function test_server_errors_are_not_stored(): void
    {
        $this->resource->expects($this->never())->method('complete');
        $this->resource->expects($this->once())->method('release')->with('scope');

        $this->idempotency->finish('scope', 500, '{}');
    }

    public function test_conflicts_with_a_running_request_are_not_stored(): void
    {
        $this->resource->expects($this->never())->method('complete');
        $this->resource->expects($this->once())->method('release')->with('scope');

        $this->idempotency->finish('scope', 409, '{}');
    }

    /**
     * @return array<string, mixed>
     */
    private function record(string $requestHash, ?int $status, ?string $response, ?int $createdAt = null): array
    {
        return [
            'request_hash' => $requestHash,
            'http_status' => $status,
            'response' => $response,
            'created_at' => gmdate('Y-m-d H:i:s', $createdAt ?? time()),
        ];
    }

    private function catch(callable $call): ApiException
    {
        try {
            $call();
        } catch (ApiException $exception) {
            return $exception;
        }
        $this->fail('Expected an ApiException.');
    }
}
