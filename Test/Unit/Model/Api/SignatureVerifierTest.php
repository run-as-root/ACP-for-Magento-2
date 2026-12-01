<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Api;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\SignatureVerifier;

final class SignatureVerifierTest extends TestCase
{
    private const SECRET = 'shared-secret';
    private const BODY = '{"line_items":[{"id":"MUG-350"}]}';

    public function test_base64url_signature_is_accepted(): void
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $mac = hash_hmac('sha256', $timestamp . '.' . self::BODY, self::SECRET, true);

        (new SignatureVerifier())->verify(
            rtrim(strtr(base64_encode($mac), '+/', '-_'), '='),
            $timestamp,
            self::BODY,
            self::SECRET,
            300
        );
        $this->addToAssertionCount(1);
    }

    public function test_hex_signature_is_accepted(): void
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        (new SignatureVerifier())->verify(
            hash_hmac('sha256', $timestamp . '.' . self::BODY, self::SECRET),
            $timestamp,
            self::BODY,
            self::SECRET,
            300
        );
        $this->addToAssertionCount(1);
    }

    public function test_signature_of_another_body_is_rejected(): void
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $signature = hash_hmac('sha256', $timestamp . '.{"line_items":[]}', self::SECRET);

        $this->assertRejected($signature, $timestamp);
    }

    public function test_old_timestamp_is_rejected(): void
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
        $signature = hash_hmac('sha256', $timestamp . '.' . self::BODY, self::SECRET);

        $this->assertRejected($signature, $timestamp);
    }

    public function test_missing_headers_are_rejected(): void
    {
        $this->assertRejected('', '');
    }

    public function test_missing_secret_is_a_configuration_error(): void
    {
        try {
            (new SignatureVerifier())->verify('abc', gmdate('c'), self::BODY, '', 300);
            $this->fail('Expected an ApiException.');
        } catch (ApiException $exception) {
            $this->assertSame(503, $exception->getHttpStatus());
        }
    }

    private function assertRejected(string $signature, string $timestamp): void
    {
        try {
            (new SignatureVerifier())->verify($signature, $timestamp, self::BODY, self::SECRET, 300);
            $this->fail('Expected an ApiException.');
        } catch (ApiException $exception) {
            $this->assertSame(401, $exception->getHttpStatus());
            $this->assertSame('invalid_signature', $exception->getErrorCode());
        }
    }
}
