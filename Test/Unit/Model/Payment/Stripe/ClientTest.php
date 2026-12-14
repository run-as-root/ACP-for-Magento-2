<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2026 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Payment\Stripe;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\ConfigurationMismatchException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\Stripe\Client;

final class ClientTest extends TestCase
{
    public function test_insecure_override_fails_before_creating_a_transport(): void
    {
        $factory = $this->createMock(CurlFactory::class);
        $factory->expects($this->never())->method('create');
        $client = new Client($factory, $this->config('http://stub.example.test/'));

        $this->expectException(ConfigurationMismatchException::class);
        $this->expectExceptionMessage('acp/stripe/api_base');
        $client->post('/v1/payment_intents', [], 3);
    }

    public function test_https_preserves_authentication_and_idempotency(): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->expects($this->once())->method('setOption')->with(CURLOPT_FOLLOWLOCATION, false);
        $curl->expects($this->once())->method('setCredentials')->with('fixture', '');
        $headers = [];
        $curl->method('addHeader')->willReturnCallback(
            static function (string $name, string $value) use (&$headers): void {
                $headers[$name] = $value;
            }
        );
        $curl->expects($this->once())->method('post')
            ->with('https://stub.example.test:8443/api/v1/payment_intents', 'amount=7400');
        $curl->method('getStatus')->willReturn(200);
        $curl->method('getBody')->willReturn('{"id":"pi_example"}');
        $factory = $this->createMock(CurlFactory::class);
        $factory->expects($this->once())->method('create')->willReturn($curl);
        $client = new Client($factory, $this->config('https://stub.example.test:8443/api/'));

        $response = $client->post('/v1/payment_intents', ['amount' => 7400], 3, 'attempt-1');

        $this->assertSame(['status' => 200, 'body' => ['id' => 'pi_example']], $response);
        $this->assertSame('attempt-1', $headers['Idempotency-Key']);
        $this->assertSame('2025-03-31.basil', $headers['Stripe-Version']);
    }

    public function test_empty_override_keeps_the_stripe_default(): void
    {
        $this->assertSame('https://api.stripe.com', $this->config('')->getStripeApiBase(3));
    }

    private function config(string $base): Config
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnMap([
            ['acp/stripe/api_base', ScopeInterface::SCOPE_STORE, 3, $base],
            ['acp/stripe/secret_key', ScopeInterface::SCOPE_STORE, 3, 'fixture'],
            ['acp/stripe/api_version', ScopeInterface::SCOPE_STORE, 3, '2025-03-31.basil'],
        ]);

        return new Config($scope);
    }
}
