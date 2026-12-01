<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Mcp;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Authenticator;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\CanonicalJson;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Dispatcher;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Idempotency;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Result;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\SessionService;
use RunAsRoot\AgenticCommerceProtocol\Model\Mcp\Server;
use RunAsRoot\AgenticCommerceProtocol\Model\Mcp\ToolCatalog;

final class ServerTest extends TestCase
{
    private const SESSION = '{"id":"cs_1","status":"ready_for_payment","capabilities":{},"messages":[]}';

    /** @var Dispatcher&MockObject */
    private Dispatcher $dispatcher;
    /** @var Authenticator&MockObject */
    private Authenticator $authenticator;
    private Server $server;

    protected function setUp(): void
    {
        $catalog = $this->createMock(ToolCatalog::class);
        $catalog->method('getTools')->willReturn([(object)['name' => 'create_checkout_session']]);

        $this->dispatcher = $this->getMockBuilder(Dispatcher::class)
            ->setConstructorArgs([
                $this->createMock(Idempotency::class),
                new CanonicalJson(),
                $this->createMock(SessionService::class),
                $this->createMock(LoggerInterface::class),
            ])
            ->onlyMethods(['dispatch'])
            ->getMock();
        $this->authenticator = $this->createMock(Authenticator::class);

        $this->server = new Server(
            $catalog,
            $this->dispatcher,
            $this->authenticator,
            new CanonicalJson(),
            $this->createMock(LoggerInterface::class)
        );
    }

    public function test_initialize_echoes_a_supported_protocol_version(): void
    {
        $response = $this->request('initialize', ['protocolVersion' => '2025-06-18']);

        $this->assertSame('2025-06-18', $response['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $response['result']['capabilities']);
        $this->assertSame(7, $response['id']);
    }

    public function test_initialize_offers_the_newest_version_for_an_unknown_one(): void
    {
        $response = $this->request('initialize', ['protocolVersion' => '1999-01-01']);

        $this->assertSame(Server::PROTOCOL_VERSIONS[0], $response['result']['protocolVersion']);
    }

    public function test_ping_returns_an_empty_object(): void
    {
        $this->assertSame('{}', json_encode($this->request('ping')['result']));
    }

    public function test_tools_are_listed(): void
    {
        $this->assertSame('create_checkout_session', $this->request('tools/list')['result']['tools'][0]->name);
    }

    public function test_notifications_and_client_responses_get_no_reply(): void
    {
        $this->assertNull($this->server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], 1, 'k'));
        $this->assertNull($this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'result' => []], 1, 'k'));
    }

    public function test_unknown_method(): void
    {
        $this->assertSame(-32601, $this->request('resources/list')['error']['code']);
    }

    /**
     * @dataProvider invalidMessageProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidMessageProvider')]
    public function test_invalid_messages(mixed $message): void
    {
        $response = $this->server->handle($message, 1, 'k');

        $this->assertSame(-32600, $response['error']['code']);
        $this->assertNull($response['id']);
    }

    public static function invalidMessageProvider(): array
    {
        return [
            'not an object' => ['ping'],
            'empty' => [[]],
            'wrong version' => [['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping']],
            'no method, no result' => [['jsonrpc' => '2.0', 'id' => 1]],
            'method is not a string' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 5]],
            'id is an object' => [['jsonrpc' => '2.0', 'id' => ['a' => 1], 'method' => 'ping']],
        ];
    }

    public function test_create_maps_meta_and_payload(): void
    {
        $payload = ['line_items' => [['id' => 'sku-1']], 'currency' => 'eur'];
        $this->dispatcher->expects($this->once())->method('dispatch')
            ->with(Dispatcher::CREATE, null, $payload, 3, 'caller', 'idem-1')
            ->willReturn(new Result(201, self::SESSION));

        $response = $this->call('create_checkout_session', [
            'meta' => ['api_version' => '2026-04-17', 'idempotency_key' => 'idem-1', 'future_field' => true],
            'payload' => $payload,
        ]);

        $result = $response['result'];
        $this->assertFalse($result['isError']);
        $this->assertSame(self::SESSION, $result['content'][0]['text']);
        $this->assertSame('cs_1', $result['structuredContent']->id);
        // empty objects must stay objects
        $this->assertStringContainsString('"capabilities":{}', (string)json_encode($response));
    }

    public function test_get_needs_no_payload_and_no_idempotency_key(): void
    {
        $this->dispatcher->expects($this->once())->method('dispatch')
            ->with(Dispatcher::GET, 'cs_1', [], 3, 'caller', null)
            ->willReturn(new Result(200, self::SESSION));

        $response = $this->call('get_checkout_session', ['meta' => ['api_version' => '2026-04-17'], 'id' => 'cs_1']);

        $this->assertArrayHasKey('result', $response);
    }

    public function test_cancel_payload_is_optional(): void
    {
        $this->dispatcher->expects($this->once())->method('dispatch')
            ->with(Dispatcher::CANCEL, 'cs_1', [], 3, 'caller', null)
            ->willReturn(new Result(200, self::SESSION));

        $this->call('cancel_checkout_session', ['meta' => ['api_version' => '2026-04-17'], 'id' => 'cs_1']);
    }

    public function test_complete_and_update_are_mapped(): void
    {
        $operations = [];
        $this->dispatcher->method('dispatch')->willReturnCallback(
            function (string $operation) use (&$operations): Result {
                $operations[] = $operation;

                return new Result(200, self::SESSION);
            }
        );
        $arguments = ['meta' => ['api_version' => '2026-01-30'], 'id' => 'cs_1', 'payload' => ['a' => 1]];

        $this->call('update_checkout_session', $arguments);
        $this->call('complete_checkout_session', $arguments);

        $this->assertSame([Dispatcher::UPDATE, Dispatcher::COMPLETE], $operations);
    }

    public function test_acp_errors_become_json_rpc_errors_with_the_error_object_as_data(): void
    {
        $error = '{"type":"invalid_request","code":"not_found","message":"Checkout session not found."}';
        $this->dispatcher->method('dispatch')->willReturn(new Result(404, $error));

        $response = $this->call('get_checkout_session', ['meta' => ['api_version' => '2026-04-17'], 'id' => 'cs_x']);

        $this->assertArrayNotHasKey('result', $response);
        $this->assertSame(-32000, $response['error']['code']);
        $this->assertSame('Checkout session not found.', $response['error']['message']);
        $this->assertSame('not_found', $response['error']['data']->code);
    }

    public function test_missing_and_unsupported_api_versions_are_acp_errors(): void
    {
        $this->dispatcher->expects($this->never())->method('dispatch');

        $missing = $this->call('get_checkout_session', ['meta' => ['request_id' => 'r'], 'id' => 'cs_1']);
        $unsupported = $this->call('get_checkout_session', ['meta' => ['api_version' => '2020-01-01'], 'id' => 'cs_1']);

        $this->assertSame('missing_api_version', $missing['error']['data']->code);
        $this->assertSame('meta.api_version is required.', $missing['error']['message']);
        $this->assertSame('unsupported_api_version', $unsupported['error']['data']->code);
        $this->assertContains('2026-04-17', $unsupported['error']['data']->supported_versions);
    }

    /**
     * @dataProvider malformedCallProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedCallProvider')]
    public function test_malformed_tool_calls_are_invalid_params(string $tool, mixed $arguments): void
    {
        $this->dispatcher->expects($this->never())->method('dispatch');

        $this->assertSame(-32602, $this->call($tool, $arguments)['error']['code']);
    }

    public static function malformedCallProvider(): array
    {
        $meta = ['api_version' => '2026-04-17'];

        return [
            'unknown tool' => ['delete_everything', ['meta' => $meta]],
            'no meta' => ['create_checkout_session', ['payload' => ['a' => 1]]],
            'meta is a list' => ['create_checkout_session', ['meta' => ['x'], 'payload' => ['a' => 1]]],
            'arguments is a string' => ['create_checkout_session', 'x'],
            'no id' => ['get_checkout_session', ['meta' => $meta]],
            'id is a number' => ['get_checkout_session', ['meta' => $meta, 'id' => 5]],
            'no payload on create' => ['create_checkout_session', ['meta' => $meta]],
            'no payload on complete' => ['complete_checkout_session', ['meta' => $meta, 'id' => 'cs_1']],
            'payload is a list' => ['update_checkout_session', ['meta' => $meta, 'id' => 'cs_1', 'payload' => [1]]],
        ];
    }

    public function test_an_impossible_session_id_is_not_found(): void
    {
        $this->dispatcher->expects($this->never())->method('dispatch');

        $response = $this->call('get_checkout_session', ['meta' => ['api_version' => '2026-04-17'], 'id' => '../x']);

        $this->assertSame('not_found', $response['error']['data']->code);
    }

    public function test_an_invalid_idempotency_key_is_rejected(): void
    {
        $this->dispatcher->expects($this->never())->method('dispatch');

        $response = $this->call('create_checkout_session', [
            'meta' => ['api_version' => '2026-04-17', 'idempotency_key' => str_repeat('k', 256)],
            'payload' => ['a' => 1],
        ]);

        $this->assertSame('meta.idempotency_key', $response['error']['data']->param);
    }

    public function test_the_signature_covers_the_canonical_payload(): void
    {
        $this->authenticator->expects($this->once())->method('verifySignature')
            ->with('sig', '2026-12-01T10:00:00Z', '{"a":1,"b":{"c":2,"d":1}}', 3);
        $this->dispatcher->method('dispatch')->willReturn(new Result(200, self::SESSION));

        $this->call('update_checkout_session', [
            'meta' => ['api_version' => '2026-04-17', 'signature' => 'sig', 'timestamp' => '2026-12-01T10:00:00Z'],
            'id' => 'cs_1',
            'payload' => ['b' => ['d' => 1, 'c' => 2], 'a' => 1],
        ]);
    }

    public function test_a_failed_signature_is_an_acp_error(): void
    {
        $this->authenticator->method('verifySignature')
            ->willThrowException(new ApiException(401, 'invalid_signature', 'Request signature verification failed.'));
        $this->dispatcher->expects($this->never())->method('dispatch');

        $response = $this->call('get_checkout_session', ['meta' => ['api_version' => '2026-04-17'], 'id' => 'cs_1']);

        $this->assertSame('invalid_signature', $response['error']['data']->code);
    }

    public function test_unexpected_failures_are_internal_errors(): void
    {
        $this->dispatcher->method('dispatch')->willThrowException(new \LogicException('boom'));

        $response = $this->call('get_checkout_session', ['meta' => ['api_version' => '2026-04-17'], 'id' => 'cs_1']);

        $this->assertSame(-32603, $response['error']['code']);
        $this->assertStringNotContainsString('boom', (string)json_encode($response));
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $tool, mixed $arguments): array
    {
        return $this->request('tools/call', ['name' => $tool, 'arguments' => $arguments]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        $response = $this->server->handle(
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params],
            3,
            'caller'
        );
        $this->assertIsArray($response);

        return $response;
    }
}
