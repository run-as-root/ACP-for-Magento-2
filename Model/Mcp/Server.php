<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Mcp;

use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Authenticator;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\CanonicalJson;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Dispatcher;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Result;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;

/**
 * A stateless Model Context Protocol server for the protocol's MCP transport binding:
 * the five checkout operations as tools, each taking `meta`, `id` and `payload`.
 *
 * Handles one decoded JSON-RPC message at a time; the HTTP side lives in the controller.
 */
class Server
{
    /** Newest first. */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const OPERATIONS = [
        'create_checkout_session' => Dispatcher::CREATE,
        'get_checkout_session' => Dispatcher::GET,
        'update_checkout_session' => Dispatcher::UPDATE,
        'complete_checkout_session' => Dispatcher::COMPLETE,
        'cancel_checkout_session' => Dispatcher::CANCEL,
    ];
    private const SESSION_ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    public function __construct(
        private readonly ToolCatalog $toolCatalog,
        private readonly Dispatcher $dispatcher,
        private readonly Authenticator $authenticator,
        private readonly CanonicalJson $canonicalJson,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param mixed $message one decoded JSON-RPC message
     * @return array<string, mixed>|null the response, or null when the message needs none
     */
    public function handle(mixed $message, int $storeId, string $identity): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->error(null, new RpcException(RpcException::INVALID_REQUEST, 'Invalid JSON-RPC request.'));
        }
        if (!array_key_exists('method', $message)) {
            // a response to a server request; this server never sends any
            return array_key_exists('result', $message) || array_key_exists('error', $message)
                ? null
                : $this->error(null, new RpcException(RpcException::INVALID_REQUEST, 'Invalid JSON-RPC request.'));
        }
        if (!array_key_exists('id', $message)) {
            return null; // a notification
        }

        $id = $message['id'];
        $method = $message['method'];
        $params = $message['params'] ?? [];
        if (!is_string($method) || !(is_string($id) || is_int($id)) || !is_array($params)) {
            return $this->error(null, new RpcException(RpcException::INVALID_REQUEST, 'Invalid JSON-RPC request.'));
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->toolCatalog->getTools()],
                'tools/call' => $this->callTool($params, $storeId, $identity),
                default => throw new RpcException(
                    RpcException::METHOD_NOT_FOUND,
                    sprintf('Method not found: %s', substr($method, 0, 64))
                ),
            };

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (RpcException $exception) {
            return $this->error($id, $exception);
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: MCP request failed', ['exception' => $exception]);

            return $this->error($id, new RpcException(RpcException::INTERNAL_ERROR, 'Internal error.'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function error(string|int|null $id, RpcException $exception): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $exception->toArray()];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true)
                ? $requested
                : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => 'acp-for-magento-2',
                'title' => 'Agentic Commerce Protocol checkout',
                'version' => Config::API_VERSION,
            ],
            'instructions' => sprintf(
                'Checkout tools of the Agentic Commerce Protocol. Pass meta.api_version "%s" with every call.',
                Config::API_VERSION
            ),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws RpcException
     */
    private function callTool(array $params, int $storeId, string $identity): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || !isset(self::OPERATIONS[$name])) {
            throw new RpcException(
                RpcException::INVALID_PARAMS,
                sprintf('Unknown tool: %s', is_string($name) ? substr($name, 0, 64) : '')
            );
        }
        $operation = self::OPERATIONS[$name];

        $arguments = $params['arguments'] ?? [];
        $meta = is_array($arguments) ? ($arguments['meta'] ?? null) : null;
        if (!$this->isObject($meta)) {
            throw new RpcException(RpcException::INVALID_PARAMS, 'arguments.meta is required.');
        }

        $sessionId = null;
        if ($operation !== Dispatcher::CREATE) {
            $sessionId = $arguments['id'] ?? null;
            if (!is_string($sessionId) || $sessionId === '') {
                throw new RpcException(RpcException::INVALID_PARAMS, 'arguments.id is required.');
            }
        }

        $payload = $operation === Dispatcher::GET ? [] : ($arguments['payload'] ?? null);
        if ($payload === null && $operation === Dispatcher::CANCEL) {
            $payload = [];
        }
        if ($payload === null) {
            throw new RpcException(RpcException::INVALID_PARAMS, 'arguments.payload is required.');
        }
        if (!$this->isObject($payload)) {
            throw new RpcException(RpcException::INVALID_PARAMS, 'arguments.payload must be an object.');
        }

        $result = $this->run($operation, $sessionId, $payload, $meta, $storeId, $identity);
        $body = json_decode($result->body);
        if ($result->isError()) {
            throw new RpcException(
                RpcException::ACP_ERROR,
                is_string($body->message ?? null) ? $body->message : 'The request failed.',
                $body
            );
        }

        return [
            'content' => [['type' => 'text', 'text' => $result->body]],
            'structuredContent' => $body,
            'isError' => false,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $meta
     */
    private function run(
        string $operation,
        ?string $sessionId,
        array $payload,
        array $meta,
        int $storeId,
        string $identity
    ): Result {
        try {
            $this->dispatcher->assertSupportedVersion($this->string($meta, 'api_version'), 'meta.api_version');
            if ($sessionId !== null && preg_match(self::SESSION_ID_PATTERN, $sessionId) !== 1) {
                throw ApiException::notFound();
            }
            $this->authenticator->verifySignature(
                $this->string($meta, 'signature'),
                $this->string($meta, 'timestamp'),
                $this->canonicalJson->encode($payload),
                $storeId
            );

            $key = $meta['idempotency_key'] ?? null;
            if ($key !== null
                && (!is_string($key) || $key === '' || strlen($key) > Dispatcher::MAX_IDEMPOTENCY_KEY_LENGTH)
            ) {
                throw ApiException::invalid(
                    'meta.idempotency_key must be a string of 1 to 255 characters.',
                    'meta.idempotency_key'
                );
            }
        } catch (ApiException $exception) {
            return new Result($exception->getHttpStatus(), $this->dispatcher->encode($exception->toArray()));
        }

        return $this->dispatcher->dispatch($operation, $sessionId, $payload, $storeId, $identity, $key);
    }

    /**
     * A decoded JSON object. An empty one cannot be told from an empty list and is accepted.
     */
    private function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function string(array $meta, string $field): string
    {
        return is_string($meta[$field] ?? null) ? $meta[$field] : '';
    }
}
