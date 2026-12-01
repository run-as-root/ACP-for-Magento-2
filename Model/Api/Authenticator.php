<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Api;

use Magento\Framework\App\RequestInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;

/**
 * Checks the bearer API key and, when enabled, the request signature.
 */
class Authenticator
{
    public function __construct(
        private readonly Config $config,
        private readonly SignatureVerifier $signatureVerifier
    ) {
    }

    /**
     * @return string an identifier of the authenticated caller, safe to store
     * @throws ApiException
     */
    public function authenticate(RequestInterface $request, int $storeId): string
    {
        $apiKey = $this->config->getApiKey($storeId);
        if ($apiKey === null) {
            throw new ApiException(
                503,
                'not_configured',
                'The checkout API has no API key configured.',
                null,
                ApiException::TYPE_SERVICE_UNAVAILABLE
            );
        }

        $header = (string)$request->getHeader('Authorization');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches) !== 1
            || !hash_equals($apiKey, $matches[1])
        ) {
            throw new ApiException(
                401,
                'unauthorized',
                'Missing or invalid API key.',
                null,
                ApiException::TYPE_INVALID_REQUEST,
                [],
                ['WWW-Authenticate' => 'Bearer']
            );
        }

        if ($this->config->isSignatureRequired($storeId)) {
            $this->signatureVerifier->verify(
                (string)$request->getHeader('Signature'),
                (string)$request->getHeader('Timestamp'),
                (string)$request->getContent(),
                (string)$this->config->getSignatureSecret($storeId),
                $this->config->getTimestampTolerance($storeId)
            );
        }

        return substr(hash('sha256', $apiKey), 0, 16);
    }
}
