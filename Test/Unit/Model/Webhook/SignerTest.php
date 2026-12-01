<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Webhook;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Signer;

final class SignerTest extends TestCase
{
    public function test_signature_has_the_format_of_the_protocol(): void
    {
        $signature = (new Signer())->sign('{"type":"order_create"}', 'whsec_test', 1709123456);

        $this->assertMatchesRegularExpression('/^t=\d+,v1=[a-f0-9]{64}$/', $signature);
        $this->assertSame(
            't=1709123456,v1=' . hash_hmac('sha256', '1709123456.{"type":"order_create"}', 'whsec_test'),
            $signature
        );
    }

    public function test_signature_depends_on_body_secret_and_time(): void
    {
        $signer = new Signer();
        $signature = $signer->sign('{}', 'secret', 100);

        $this->assertNotSame($signature, $signer->sign('{"a":1}', 'secret', 100));
        $this->assertNotSame($signature, $signer->sign('{}', 'other', 100));
        $this->assertNotSame($signature, $signer->sign('{}', 'secret', 101));
    }
}
