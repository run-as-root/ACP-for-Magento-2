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
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\CanonicalJson;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Dispatcher;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Idempotency;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\SessionService;

final class DispatcherTest extends TestCase
{
    /** @var Idempotency&MockObject */
    private Idempotency $idempotency;
    /** @var SessionService&MockObject */
    private SessionService $sessions;
    private Dispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->idempotency = $this->createMock(Idempotency::class);
        $this->idempotency->method('scope')->willReturnCallback(
            static fn (string $identity, string $endpoint, string $key): string => "$identity|$endpoint|$key"
        );
        $this->sessions = $this->createMock(SessionService::class);
        $this->dispatcher = new Dispatcher(
            $this->idempotency,
            new CanonicalJson(),
            $this->sessions,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function test_create_is_stored_under_its_idempotency_key(): void
    {
        $this->sessions->method('create')->with(['a' => 1], 2)->willReturn(['id' => 'cs_1']);
        $this->idempotency->method('begin')->willReturn(null);
        $this->idempotency->expects($this->once())->method('finish')
            ->with('caller:2|checkout_sessions//|key-1', 201, '{"id":"cs_1"}');

        $result = $this->dispatcher->dispatch(Dispatcher::CREATE, null, ['a' => 1], 2, 'caller', 'key-1');

        $this->assertSame(201, $result->status);
        $this->assertSame('{"id":"cs_1"}', $result->body);
        $this->assertFalse($result->replayed);
    }

    /**
     * @dataProvider scopeProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scopeProvider')]
    public function test_operations_have_separate_idempotency_scopes(string $operation, string $scope): void
    {
        $this->idempotency->method('begin')->willReturn(null);
        $this->idempotency->expects($this->once())->method('finish')->with($scope, 200, $this->anything());

        $this->dispatcher->dispatch($operation, 'cs_1', [], 2, 'caller', 'key-1');
    }

    public static function scopeProvider(): array
    {
        return [
            [Dispatcher::UPDATE, 'caller:2|checkout_sessions/cs_1/|key-1'],
            [Dispatcher::COMPLETE, 'caller:2|checkout_sessions/cs_1/complete|key-1'],
            [Dispatcher::CANCEL, 'caller:2|checkout_sessions/cs_1/cancel|key-1'],
        ];
    }

    public function test_a_replay_does_not_run_the_operation(): void
    {
        $this->idempotency->method('begin')->willReturn(['status' => 201, 'body' => '{"id":"cs_1"}']);
        $this->sessions->expects($this->never())->method('create');

        $result = $this->dispatcher->dispatch(Dispatcher::CREATE, null, [], 2, 'caller', 'key-1');

        $this->assertTrue($result->replayed);
        $this->assertSame(201, $result->status);
    }

    public function test_without_a_key_nothing_is_stored(): void
    {
        $this->sessions->method('update')->willReturn(['id' => 'cs_1']);
        $this->idempotency->expects($this->never())->method('begin');
        $this->idempotency->expects($this->never())->method('finish');

        $this->assertSame(200, $this->dispatcher->dispatch(Dispatcher::UPDATE, 'cs_1', [], 2, 'caller', null)->status);
    }

    public function test_get_never_uses_idempotency(): void
    {
        $this->sessions->method('get')->with('cs_1', 2)->willReturn(['id' => 'cs_1']);
        $this->idempotency->expects($this->never())->method('begin');

        $this->assertSame(200, $this->dispatcher->dispatch(Dispatcher::GET, 'cs_1', [], 2, 'caller', 'key-1')->status);
    }

    public function test_an_api_error_is_stored_and_returned(): void
    {
        $this->idempotency->method('begin')->willReturn(null);
        $this->sessions->method('create')->willThrowException(ApiException::missing('$.line_items'));
        $this->idempotency->expects($this->once())->method('finish')->with($this->anything(), 400, $this->anything());

        $result = $this->dispatcher->dispatch(Dispatcher::CREATE, null, [], 2, 'caller', 'key-1');

        $this->assertTrue($result->isError());
        $this->assertSame('$.line_items', json_decode($result->body)->param);
    }

    public function test_an_idempotency_error_does_not_overwrite_the_stored_response(): void
    {
        $this->idempotency->method('begin')->willThrowException(
            new ApiException(409, 'idempotency_in_flight', 'Busy', null, 'invalid_request', [], ['Retry-After' => '2'])
        );
        $this->idempotency->expects($this->never())->method('finish');

        $result = $this->dispatcher->dispatch(Dispatcher::CREATE, null, [], 2, 'caller', 'key-1');

        $this->assertSame(409, $result->status);
        $this->assertSame(['Retry-After' => '2'], $result->headers);
    }

    public function test_an_unexpected_failure_releases_the_key_and_hides_the_cause(): void
    {
        $this->idempotency->method('begin')->willReturn(null);
        $this->sessions->method('complete')->willThrowException(new \RuntimeException('db password'));
        $this->idempotency->expects($this->once())->method('release');

        $result = $this->dispatcher->dispatch(Dispatcher::COMPLETE, 'cs_1', [], 2, 'caller', 'key-1');

        $this->assertSame(500, $result->status);
        $this->assertStringNotContainsString('db password', $result->body);
        $this->assertSame('processing_error', json_decode($result->body)->type);
    }

    public function test_version_check(): void
    {
        $this->dispatcher->assertSupportedVersion('2026-04-17', 'API-Version header');

        try {
            $this->dispatcher->assertSupportedVersion('', 'API-Version header');
            $this->fail('Expected an ApiException.');
        } catch (ApiException $exception) {
            $this->assertSame('missing_api_version', $exception->getErrorCode());
            $this->assertSame('API-Version header is required.', $exception->getMessage());
        }
    }
}
