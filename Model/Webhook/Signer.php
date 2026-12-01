<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Webhook;

/**
 * Signs webhook payloads the way the protocol defines: `Merchant-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>`
 * over `<timestamp>.<raw body>`.
 */
class Signer
{
    public function sign(string $body, string $secret, int $timestamp): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $body, $secret));
    }
}
