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
 * The outcome of one checkout operation, independent of the transport that carried the request.
 */
class Result
{
    /**
     * @param string $body the response as JSON: a checkout session, or an ACP error object when $status >= 400
     * @param array<string, string> $headers additional response headers, e.g. Retry-After
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly bool $replayed = false,
        public readonly array $headers = []
    ) {
    }

    public function isError(): bool
    {
        return $this->status >= 400;
    }
}
