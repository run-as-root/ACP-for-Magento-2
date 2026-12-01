<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Api;

use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\SessionService;

/**
 * Runs one checkout operation for an authenticated caller: idempotency, the operation itself and
 * the translation of failures into ACP error objects. Shared by the REST and the MCP transport.
 */
class Dispatcher
{
    public const CREATE = 'create';
    public const GET = 'get';
    public const UPDATE = 'update';
    public const COMPLETE = 'complete';
    public const CANCEL = 'cancel';

    public const MAX_IDEMPOTENCY_KEY_LENGTH = 255;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(
        private readonly Idempotency $idempotency,
        private readonly CanonicalJson $canonicalJson,
        private readonly SessionService $sessionService,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string $source where the version came from, for the error message: "API-Version header"
     * @throws ApiException
     */
    public function assertSupportedVersion(string $version, string $source): void
    {
        if (in_array($version, Config::SUPPORTED_VERSIONS, true)) {
            return;
        }

        throw new ApiException(
            400,
            $version === '' ? 'missing_api_version' : 'unsupported_api_version',
            $version === ''
                ? sprintf('%s is required.', $source)
                : sprintf("API version '%s' is not supported", $version),
            null,
            ApiException::TYPE_INVALID_REQUEST,
            ['supported_versions' => Config::SUPPORTED_VERSIONS]
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param string|null $idempotencyKey null runs the operation without idempotency protection
     */
    public function dispatch(
        string $operation,
        ?string $sessionId,
        array $body,
        int $storeId,
        string $identity,
        ?string $idempotencyKey
    ): Result {
        $scope = null;

        try {
            if ($operation === self::GET) {
                return new Result(200, $this->encode($this->sessionService->get((string)$sessionId, $storeId)));
            }

            if ($idempotencyKey !== null) {
                $action = match ($operation) {
                    self::COMPLETE, self::CANCEL => $operation,
                    default => '',
                };
                $endpoint = 'checkout_sessions/' . $sessionId . '/' . $action;
                $scope = $this->idempotency->scope($identity . ':' . $storeId, $endpoint, $idempotencyKey);
                $replay = $this->idempotency->begin($scope, $this->canonicalJson->hash($body));
                if ($replay !== null) {
                    return new Result($replay['status'], $replay['body'], true);
                }
            }

            [$status, $payload] = $this->run($operation, $sessionId, $body, $storeId);
            $json = $this->encode($payload);
            if ($scope !== null) {
                $this->idempotency->finish($scope, $status, $json);
            }

            return new Result($status, $json);
        } catch (ApiException $exception) {
            $json = $this->encode($exception->toArray());
            if ($scope !== null && !str_starts_with($exception->getErrorCode(), 'idempotency_')) {
                $this->idempotency->finish($scope, $exception->getHttpStatus(), $json);
            }

            return new Result($exception->getHttpStatus(), $json, false, $exception->getHeaders());
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: checkout request failed', ['exception' => $exception]);
            if ($scope !== null) {
                $this->idempotency->release($scope);
            }

            return $this->internalError();
        }
    }

    public function internalError(): Result
    {
        $error = new ApiException(
            500,
            'internal_error',
            'The request could not be processed.',
            null,
            ApiException::TYPE_PROCESSING_ERROR
        );

        return new Result(500, $this->encode($error->toArray()));
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function run(string $operation, ?string $sessionId, array $body, int $storeId): array
    {
        if ($operation === self::CREATE) {
            return [201, $this->sessionService->create($body, $storeId)];
        }

        return [200, match ($operation) {
            self::COMPLETE => $this->sessionService->complete((string)$sessionId, $body, $storeId),
            self::CANCEL => $this->sessionService->cancel((string)$sessionId, $body, $storeId),
            default => $this->sessionService->update((string)$sessionId, $body, $storeId),
        }];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function encode(array $payload): string
    {
        return (string)json_encode($payload, self::JSON_FLAGS);
    }
}
