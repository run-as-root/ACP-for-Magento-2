<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Controller\Mcp;

use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Authenticator;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Dispatcher;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Mcp\RpcException;
use RunAsRoot\AgenticCommerceProtocol\Model\Mcp\Server;

/**
 * The MCP endpoint (Streamable HTTP transport) of the checkout API.
 *
 * Stateless: every POST is answered with one JSON body, there are no MCP sessions and no
 * server-sent event streams. Authentication is the bearer API key of the REST API, so Magento's
 * form key check does not apply.
 */
class Index implements ActionInterface, CsrfAwareActionInterface
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    private const MAX_BATCH_SIZE = 20;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $rawFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config,
        private readonly Authenticator $authenticator,
        private readonly Dispatcher $dispatcher,
        private readonly Server $server,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        try {
            $storeId = (int)$this->storeManager->getStore()->getId();
            if (!$this->config->isMcpEnabled($storeId)) {
                throw ApiException::notFound('The MCP endpoint is not enabled.');
            }
            if (strtoupper((string)$this->request->getMethod()) !== 'POST') {
                // no event stream to open with GET, no session to end with DELETE
                throw new ApiException(405, 'method_not_allowed', 'Method not allowed.', null, 'invalid_request', [], [
                    'Allow' => 'POST',
                ]);
            }
            $identity = $this->authenticator->authenticateKey($this->request, $storeId);
        } catch (ApiException $exception) {
            return $this->respond(
                $exception->getHttpStatus(),
                $this->dispatcher->encode($exception->toArray()),
                $exception->getHeaders()
            );
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: MCP request failed', ['exception' => $exception]);

            return $this->rpcError(500, RpcException::INTERNAL_ERROR, 'Internal error.');
        }

        $version = (string)$this->request->getHeader('MCP-Protocol-Version');
        if ($version !== '' && !in_array($version, Server::PROTOCOL_VERSIONS, true)) {
            // the error newer MCP revisions define for this; older clients only see the HTTP status
            return $this->rpcError(400, RpcException::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version.', [
                'supported' => Server::PROTOCOL_VERSIONS,
                'requested' => substr($version, 0, 32),
            ]);
        }

        $message = json_decode((string)$this->request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->rpcError(400, RpcException::PARSE_ERROR, 'Parse error.');
        }

        if (is_array($message) && $message !== [] && array_is_list($message)) {
            if (count($message) > self::MAX_BATCH_SIZE) {
                return $this->rpcError(400, RpcException::INVALID_REQUEST, 'Too many messages in one batch.');
            }
            $responses = [];
            foreach ($message as $item) {
                $responses[] = $this->server->handle($item, $storeId, $identity);
            }
            $response = array_values(array_filter($responses, static fn (?array $item): bool => $item !== null));
            $response = $response === [] ? null : $response;
        } else {
            $response = $this->server->handle($message, $storeId, $identity);
        }

        if ($response === null) {
            return $this->respond(202, '', []);
        }

        return $this->respond(200, (string)json_encode($response, self::JSON_FLAGS), []);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function rpcError(int $status, int $code, string $message, ?array $data = null): ResultInterface
    {
        $response = $this->server->error(null, new RpcException($code, $message, $data));

        return $this->respond($status, (string)json_encode($response, self::JSON_FLAGS), []);
    }

    /**
     * @param array<string, string> $headers
     */
    private function respond(int $status, string $body, array $headers): ResultInterface
    {
        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($status);
        $result->setHeader('Cache-Control', 'no-store', true);
        if ($body !== '') {
            $result->setHeader('Content-Type', 'application/json', true);
        }
        foreach ($headers as $name => $value) {
            $result->setHeader($name, $value, true);
        }

        return $result->setContents($body);
    }
}
