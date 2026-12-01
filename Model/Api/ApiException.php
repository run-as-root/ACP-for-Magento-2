<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Api;

/**
 * An error that is reported to the agent as a flat ACP error object.
 */
class ApiException extends \RuntimeException
{
    public const TYPE_INVALID_REQUEST = 'invalid_request';
    public const TYPE_PROCESSING_ERROR = 'processing_error';
    public const TYPE_SERVICE_UNAVAILABLE = 'service_unavailable';

    /**
     * @param array<string, mixed> $extra additional top-level fields of the error object
     * @param array<string, string> $headers additional response headers
     */
    public function __construct(
        private readonly int $httpStatus,
        private readonly string $errorCode,
        string $message,
        private readonly ?string $param = null,
        private readonly string $type = self::TYPE_INVALID_REQUEST,
        private readonly array $extra = [],
        private readonly array $headers = []
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $message, ?string $param = null, string $code = 'invalid'): self
    {
        return new self(400, $code, $message, $param);
    }

    public static function missing(string $param): self
    {
        return new self(400, 'missing', sprintf('%s is required.', $param), $param);
    }

    public static function notFound(string $message = 'Checkout session not found.'): self
    {
        return new self(404, 'not_found', $message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $error = ['type' => $this->type, 'code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->param !== null) {
            $error['param'] = $this->param;
        }

        return $error + $this->extra;
    }
}
