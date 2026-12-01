<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Controller\Api;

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
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Result;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;

/**
 * The Agentic Checkout REST API: one action for all checkout session operations.
 *
 * Authentication is a bearer API key, so Magento's form key check does not apply.
 */
class Endpoint implements ActionInterface, CsrfAwareActionInterface
{
    public const PARAM_SESSION_ID = 'acp_session_id';
    public const PARAM_ACTION = 'acp_action';

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $rawFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config,
        private readonly Authenticator $authenticator,
        private readonly Dispatcher $dispatcher,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        $headers = [];

        try {
            $storeId = (int)$this->storeManager->getStore()->getId();
            if (!$this->config->isEnabled($storeId)) {
                throw ApiException::notFound('The checkout API is not enabled.');
            }

            $identity = $this->authenticator->authenticate($this->request, $storeId);
            $this->dispatcher->assertSupportedVersion(
                (string)$this->request->getHeader('API-Version'),
                'API-Version header'
            );

            $sessionId = $this->request->getParam(self::PARAM_SESSION_ID);
            $action = $this->request->getParam(self::PARAM_ACTION);
            $method = strtoupper((string)$this->request->getMethod());

            if ($method === 'GET' && $sessionId !== null && $action === null) {
                return $this->respondWith(
                    $this->dispatcher->dispatch(Dispatcher::GET, $sessionId, [], $storeId, $identity, null),
                    $headers
                );
            }
            if ($method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'Method not allowed.', null, 'invalid_request', [], [
                    'Allow' => $sessionId !== null && $action === null ? 'GET, POST' : 'POST',
                ]);
            }

            $key = (string)$this->request->getHeader('Idempotency-Key');
            if ($key === '' || strlen($key) > Dispatcher::MAX_IDEMPOTENCY_KEY_LENGTH) {
                throw new ApiException(
                    400,
                    'idempotency_key_required',
                    'Idempotency-Key header is required on all POST requests'
                );
            }
            $headers['Idempotency-Key'] = $key;

            $operation = match (true) {
                $sessionId === null => Dispatcher::CREATE,
                $action === 'complete' => Dispatcher::COMPLETE,
                $action === 'cancel' => Dispatcher::CANCEL,
                default => Dispatcher::UPDATE,
            };

            return $this->respondWith(
                $this->dispatcher->dispatch($operation, $sessionId, $this->parseBody(), $storeId, $identity, $key),
                $headers
            );
        } catch (ApiException $exception) {
            return $this->respond(
                $exception->getHttpStatus(),
                $this->dispatcher->encode($exception->toArray()),
                $headers + $exception->getHeaders()
            );
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: checkout request failed', ['exception' => $exception]);
            $error = $this->dispatcher->internalError();

            return $this->respond($error->status, $error->body, $headers);
        }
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
     * @return array<string, mixed>
     */
    private function parseBody(): array
    {
        $content = trim((string)$this->request->getContent());
        if ($content === '') {
            return [];
        }

        $body = json_decode($content, true);
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            throw ApiException::invalid('The request body must be a JSON object.', '$');
        }

        return $body;
    }

    /**
     * @param array<string, string> $headers
     */
    private function respondWith(Result $result, array $headers): ResultInterface
    {
        $headers += $result->headers;
        if ($result->replayed) {
            $headers['Idempotent-Replayed'] = 'true';
        }

        return $this->respond($result->status, $result->body, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    private function respond(int $status, string $json, array $headers): ResultInterface
    {
        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($status);
        $result->setHeader('Content-Type', 'application/json', true);
        $result->setHeader('Cache-Control', 'no-store', true);

        $requestId = (string)$this->request->getHeader('Request-Id');
        if ($requestId !== '' && preg_match('/^[\x20-\x7E]{1,255}$/', $requestId) === 1) {
            $headers['Request-Id'] = $requestId;
        }
        foreach ($headers as $name => $value) {
            $result->setHeader($name, $value, true);
        }

        return $result->setContents($json);
    }
}
