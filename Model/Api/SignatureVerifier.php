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
 * Verifies request signatures.
 *
 * The protocol leaves the algorithm to the seller. This module expects
 * HMAC-SHA256 over `<Timestamp header> + "." + <raw body>`, encoded as base64url (or hex),
 * the same construction the protocol defines for webhooks.
 */
class SignatureVerifier
{
    /**
     * @throws ApiException
     */
    public function verify(string $signature, string $timestamp, string $body, string $secret, int $tolerance): void
    {
        if ($secret === '') {
            throw new ApiException(
                503,
                'not_configured',
                'Signature validation is enabled but no secret is configured.',
                null,
                ApiException::TYPE_SERVICE_UNAVAILABLE
            );
        }
        if ($signature === '' || $timestamp === '') {
            throw new ApiException(401, 'invalid_signature', 'Signature and Timestamp headers are required.');
        }

        $time = strtotime($timestamp);
        if ($time === false || abs($this->now() - $time) > $tolerance) {
            throw new ApiException(401, 'invalid_signature', 'Timestamp outside allowed window.');
        }

        $mac = hash_hmac('sha256', $timestamp . '.' . $body, $secret, true);
        $candidates = [rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), bin2hex($mac)];
        $given = rtrim($signature, '=');
        $valid = false;
        foreach ($candidates as $candidate) {
            $valid = hash_equals($candidate, $given) || $valid;
        }
        if (!$valid) {
            throw new ApiException(401, 'invalid_signature', 'Request signature verification failed.');
        }
    }

    protected function now(): int
    {
        return time();
    }
}
