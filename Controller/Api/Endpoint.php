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
use RunAsRoot\AgenticCommerceProtocol\Model\Api\CanonicalJson;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Idempotency;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\SessionService;

/**
 * The Agentic Checkout REST API: one action for all checkout session operations.
 *
 * Authentication is a bearer API key, so Magento's form key check does not apply.
 */
class Endpoint implements ActionInterface, CsrfAwareActionInterface
{
    public const PARAM_SESSION_ID = 'acp_session_id';
    public const PARAM_ACTION = 'acp_action';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    private const MAX_IDEMPOTENCY_KEY_LENGTH = 255;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $rawFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config,
        private readonly Authenticator $authenticator,
        private readonly Idempotency $idempotency,
        private readonly CanonicalJson $canonicalJson,
        private readonly SessionService $sessionService,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        $headers = [];
        $scope = null;

        try {
            $storeId = (int)$this->storeManager->getStore()->getId();
            if (!$this->config->isEnabled($storeId)) {
                throw ApiException::notFound('The checkout API is not enabled.');
            }

            $identity = $this->authenticator->authenticate($this->request, $storeId);
            $this->assertSupportedVersion();

            $sessionId = $this->request->getParam(self::PARAM_SESSION_ID);
            $action = $this->request->getParam(self::PARAM_ACTION);
            $method = strtoupper((string)$this->request->getMethod());

            if ($method === 'GET' && $sessionId !== null && $action === null) {
                return $this->respond(200, $this->encode($this->sessionService->get($sessionId, $storeId)), $headers);
            }
            if ($method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'Method not allowed.', null, 'invalid_request', [], [
                    'Allow' => $sessionId !== null && $action === null ? 'GET, POST' : 'POST',
                ]);
            }

            $key = (string)$this->request->getHeader('Idempotency-Key');
            if ($key === '' || strlen($key) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
                throw new ApiException(
                    400,
                    'idempotency_key_required',
                    'Idempotency-Key header is required on all POST requests'
                );
            }
            $headers['Idempotency-Key'] = $key;

            $body = $this->parseBody();
            $endpoint = 'checkout_sessions/' . $sessionId . '/' . $action;
            $scope = $this->idempotency->scope($identity . ':' . $storeId, $endpoint, $key);
            $replay = $this->idempotency->begin($scope, $this->canonicalJson->hash($body));
            if ($replay !== null) {
                return $this->respond($replay['status'], $replay['body'], $headers + ['Idempotent-Replayed' => 'true']);
            }

            [$status, $payload] = $this->dispatch($sessionId, $action, $body, $storeId);
            $json = $this->encode($payload);
            $this->idempotency->finish($scope, $status, $json);

            return $this->respond($status, $json, $headers);
        } catch (ApiException $exception) {
            $json = $this->encode($exception->toArray());
            if ($scope !== null && !str_starts_with($exception->getErrorCode(), 'idempotency_')) {
                $this->idempotency->finish($scope, $exception->getHttpStatus(), $json);
            }

            return $this->respond($exception->getHttpStatus(), $json, $headers + $exception->getHeaders());
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: checkout request failed', ['exception' => $exception]);
            if ($scope !== null) {
                $this->idempotency->release($scope);
            }
            $error = new ApiException(
                500,
                'internal_error',
                'The request could not be processed.',
                null,
                ApiException::TYPE_PROCESSING_ERROR
            );

            return $this->respond(500, $this->encode($error->toArray()), $headers);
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
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function dispatch(?string $sessionId, ?string $action, array $body, int $storeId): array
    {
        if ($sessionId === null) {
            return [201, $this->sessionService->create($body, $storeId)];
        }

        return [200, match ($action) {
            'complete' => $this->sessionService->complete($sessionId, $body, $storeId),
            'cancel' => $this->sessionService->cancel($sessionId, $body, $storeId),
            default => $this->sessionService->update($sessionId, $body, $storeId),
        }];
    }

    private function assertSupportedVersion(): void
    {
        $version = (string)$this->request->getHeader('API-Version');
        if (in_array($version, Config::SUPPORTED_VERSIONS, true)) {
            return;
        }

        throw new ApiException(
            400,
            $version === '' ? 'missing_api_version' : 'unsupported_api_version',
            $version === ''
                ? 'API-Version header is required.'
                : sprintf("API version '%s' is not supported", $version),
            null,
            ApiException::TYPE_INVALID_REQUEST,
            ['supported_versions' => Config::SUPPORTED_VERSIONS]
        );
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
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return (string)json_encode($payload, self::JSON_FLAGS);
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
