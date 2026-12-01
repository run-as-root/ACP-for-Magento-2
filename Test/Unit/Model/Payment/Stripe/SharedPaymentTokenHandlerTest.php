<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Payment\Stripe;

use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Exception\PaymentDeclinedException;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Currency\MinorUnits;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\Stripe\Client;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\Stripe\SharedPaymentTokenHandler;
use RunAsRoot\AgenticCommerceProtocol\Test\Unit\StubsMagicMethods;

final class SharedPaymentTokenHandlerTest extends TestCase
{
    use StubsMagicMethods;

    private Client&MockObject $client;
    private Config&MockObject $config;
    private SharedPaymentTokenHandler $handler;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->config = $this->createMock(Config::class);
        $this->handler = new SharedPaymentTokenHandler(
            $this->client,
            $this->config,
            new MinorUnits(),
            $this->createMock(LoggerInterface::class)
        );
    }

    public function test_token_is_charged_with_the_order_total(): void
    {
        $this->client->expects($this->once())
            ->method('post')
            ->with(
                '/v1/payment_intents',
                $this->callback(function (array $params): bool {
                    $this->assertSame(5760, $params['amount']);
                    $this->assertSame('eur', $params['currency']);
                    $this->assertSame('spt_123', $params['payment_method_data[shared_payment_granted_token]']);
                    $this->assertSame('true', $params['confirm']);
                    return true;
                }),
                1,
                $this->callback('is_string')
            )
            ->willReturn(['status' => 200, 'body' => ['id' => 'pi_1', 'status' => 'succeeded', 'latest_charge' => 'ch_1']]);

        $result = $this->handler->charge($this->createOrder(), ['token' => 'spt_123']);

        $this->assertSame('pi_1', $result->transactionId);
        $this->assertSame('ch_1', $result->details['stripe_charge']);
    }

    public function test_the_same_order_and_token_use_the_same_stripe_idempotency_key(): void
    {
        $keys = [];
        $this->client->method('post')->willReturnCallback(
            function (string $path, array $params, int $storeId, ?string $key = null) use (&$keys): array {
                $keys[] = $key;
                return ['status' => 200, 'body' => ['id' => 'pi_1', 'status' => 'succeeded']];
            }
        );

        $this->handler->charge($this->createOrder(), ['token' => 'spt_123']);
        $this->handler->charge($this->createOrder(), ['token' => 'spt_123']);
        $this->handler->charge($this->createOrder(), ['token' => 'spt_456']);

        $this->assertSame($keys[0], $keys[1]);
        $this->assertNotSame($keys[0], $keys[2]);
        $this->assertStringNotContainsString('spt_', (string)$keys[0]);
    }

    public function test_declined_card(): void
    {
        $this->client->expects($this->once())->method('post')->willReturn([
            'status' => 402,
            'body' => ['error' => ['code' => 'card_declined', 'decline_code' => 'generic_decline']],
        ]);

        $this->expectException(PaymentDeclinedException::class);
        $this->handler->charge($this->createOrder(), ['token' => 'spt_123']);
    }

    public function test_payment_that_needs_authentication_is_released(): void
    {
        $paths = [];
        $this->client->method('post')->willReturnCallback(function (string $path) use (&$paths): array {
            $paths[] = $path;
            return ['status' => 200, 'body' => ['id' => 'pi_3ds', 'status' => 'requires_action']];
        });

        try {
            $this->handler->charge($this->createOrder(), ['token' => 'spt_123']);
            $this->fail('Expected a PaymentDeclinedException.');
        } catch (PaymentDeclinedException) {
            $this->assertSame(['/v1/payment_intents', '/v1/payment_intents/pi_3ds/cancel'], $paths);
        }
    }

    public function test_failed_refund_is_reported(): void
    {
        $this->client->method('post')->willReturn(['status' => 400, 'body' => []]);

        $this->expectException(\RuntimeException::class);
        $this->handler->refund('pi_1', 1);
    }

    public function test_handler_description(): void
    {
        $this->config->method('getStripeSecretKey')->willReturn('sk_test_abc');
        $this->config->method('getStripeAccountId')->willReturn('acct_123');
        $this->config->method('getStripeAcceptedBrands')->willReturn(['visa', 'mastercard']);

        $handler = $this->handler->describe(1, 'EUR');

        $this->assertSame('card_tokenized', $handler['id']);
        $this->assertSame('dev.acp.tokenized.card', $handler['name']);
        $this->assertSame('stripe', $handler['psp']);
        $this->assertSame('acct_123', $handler['config']['merchant_id']);
        $this->assertSame('sandbox', $handler['config']['environment']);
        $this->assertFalse($handler['config']['supports_3ds']);
        $this->assertStringNotContainsString('sk_test', (string)json_encode($handler));
        foreach (['version', 'spec', 'requires_delegate_payment', 'requires_pci_compliance', 'config_schema',
                     'instrument_schemas'] as $required) {
            $this->assertArrayHasKey($required, $handler);
        }
    }

    public function test_live_key_means_production(): void
    {
        $this->config->method('getStripeSecretKey')->willReturn('sk_live_abc');
        $this->config->method('getStripeAcceptedBrands')->willReturn([]);

        $this->assertSame('production', $this->handler->describe(1, 'EUR')['config']['environment']);
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $this->stub($order, 'getStoreId', 1);
        $this->stub($order, 'getOrderCurrencyCode', 'EUR');
        $this->stub($order, 'getGrandTotal', 57.6);
        $this->stub($order, 'getIncrementId', '000000001');

        return $order;
    }
}
