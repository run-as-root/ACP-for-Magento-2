<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Api;

use Magento\Framework\App\Request\Http;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\ApiException;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\Authenticator;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\SignatureVerifier;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;

final class AuthenticatorTest extends TestCase
{
    public function test_valid_key_is_accepted_and_not_leaked(): void
    {
        $identity = $this->authenticate('Bearer s3cret-key', 's3cret-key');

        $this->assertNotSame('', $identity);
        $this->assertStringNotContainsString('s3cret', $identity);
    }

    public function test_wrong_key_is_rejected(): void
    {
        $this->assertStatus(401, 'Bearer wrong', 's3cret-key');
    }

    public function test_missing_header_is_rejected(): void
    {
        $this->assertStatus(401, '', 's3cret-key');
    }

    public function test_other_schemes_are_rejected(): void
    {
        $this->assertStatus(401, 'Basic s3cret-key', 's3cret-key');
    }

    public function test_unconfigured_key_never_authenticates(): void
    {
        $this->assertStatus(503, 'Bearer ', null);
    }

    public function test_signature_is_checked_when_required(): void
    {
        $verifier = $this->createMock(SignatureVerifier::class);
        $verifier->expects($this->once())->method('verify')->with('sig', 'ts', '{}', 'sig-secret', 300);

        $this->authenticate('Bearer s3cret-key', 's3cret-key', $verifier, true);
    }

    private function assertStatus(int $status, string $header, ?string $configuredKey): void
    {
        try {
            $this->authenticate($header, $configuredKey);
            $this->fail('Expected an ApiException.');
        } catch (ApiException $exception) {
            $this->assertSame($status, $exception->getHttpStatus());
        }
    }

    private function authenticate(
        string $header,
        ?string $configuredKey,
        ?SignatureVerifier $verifier = null,
        bool $signatureRequired = false
    ): string {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn($configuredKey);
        $config->method('isSignatureRequired')->willReturn($signatureRequired);
        $config->method('getSignatureSecret')->willReturn('sig-secret');
        $config->method('getTimestampTolerance')->willReturn(300);

        $request = $this->createMock(Http::class);
        $request->method('getHeader')->willReturnMap([
            ['Authorization', false, $header],
            ['Signature', false, 'sig'],
            ['Timestamp', false, 'ts'],
        ]);
        $request->method('getContent')->willReturn('{}');

        return (new Authenticator($config, $verifier ?? $this->createMock(SignatureVerifier::class)))
            ->authenticate($request, 1);
    }
}
