<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2026 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Webhook;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render\OrderRenderer;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Sender;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Signer;

final class SenderTest extends TestCase
{
    private Queue&MockObject $queue;
    private CurlFactory&MockObject $factory;

    protected function setUp(): void
    {
        $this->factory = $this->createMock(CurlFactory::class);
        $this->queue = $this->createMock(Queue::class);
        $this->queue->method('fetchDue')->willReturn([[
            'store_id' => 3,
            'event_id' => 7,
            'event_type' => Queue::EVENT_ORDER_CREATE,
            'order_id' => 15,
            'attempts' => 0,
        ]]);
    }

    public function test_insecure_endpoint_fails_the_event_without_sending_or_logging_the_url(): void
    {
        $this->factory->expects($this->never())->method('create');
        $this->queue->expects($this->never())->method('markSent');
        $this->queue->expects($this->once())->method('markFailed')->with(
            7,
            1,
            $this->logicalAnd(
                $this->stringContains('acp/webhooks/endpoint_url'),
                $this->stringContains('HTTPS'),
                $this->logicalNot($this->stringContains('private-path'))
            )
        );

        $this->assertSame(0, $this->sender('http://example.test/private-path')->sendDue());
    }

    public function test_malformed_https_url_is_rejected(): void
    {
        $this->factory->expects($this->never())->method('create');
        $this->queue->expects($this->once())->method('markFailed')
            ->with(7, 1, $this->stringContains('acp/webhooks/endpoint_url'));

        $this->assertSame(0, $this->sender('https:///orders')->sendDue());
    }

    public function test_https_signs_the_exact_bytes_sent(): void
    {
        $url = 'https://example.test/orders?source=acp';
        $curl = $this->createMock(Curl::class);
        $this->factory->expects($this->once())->method('create')->willReturn($curl);
        $curl->expects($this->once())->method('setOption')->with(CURLOPT_FOLLOWLOCATION, false);
        $headers = [];
        $curl->method('setHeaders')->willReturnCallback(static function (array $values) use (&$headers): void {
            $headers = $values;
        });
        $body = '{"type":"order_create","data":{"id":"order/15"}}';
        $curl->expects($this->once())->method('post')->with($url, $body);
        $curl->method('getStatus')->willReturn(204);
        $this->queue->expects($this->once())->method('markSent')->with(7);

        $this->assertSame(1, $this->sender($url)->sendDue());
        $this->assertSame('acp_event_7', $headers['Request-Id']);
        $this->assertSame(1, preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $headers['Merchant-Signature'], $parts));
        $this->assertSame(hash_hmac('sha256', $parts[1] . '.' . $body, 'fixture'), $parts[2]);
    }

    private function sender(string $url): Sender
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->with('acp/webhooks/enabled', ScopeInterface::SCOPE_STORE, 3)->willReturn(true);
        $scope->method('getValue')->willReturnMap([
            ['acp/webhooks/endpoint_url', ScopeInterface::SCOPE_STORE, 3, $url],
            ['acp/webhooks/signing_secret', ScopeInterface::SCOPE_STORE, 3, 'fixture'],
        ]);
        $sessions = $this->createMock(CheckoutSession::class);
        $sessions->method('loadByOrderId')->with(15)->willReturn(new Session('session', 3));
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->method('get')->with(15)->willReturn($this->createStub(Order::class));
        $renderer = $this->createStub(OrderRenderer::class);
        $renderer->method('render')->willReturn(['id' => 'order/15']);

        return new Sender(
            $this->queue,
            new Config($scope),
            new Signer(),
            $this->factory,
            $orders,
            $sessions,
            $renderer,
            new NullLogger()
        );
    }
}
