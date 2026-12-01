<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Controller;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Controller\Api\Endpoint;
use RunAsRoot\AgenticCommerceProtocol\Controller\Discovery\Index as Discovery;
use RunAsRoot\AgenticCommerceProtocol\Controller\Mcp\Index as Mcp;
use RunAsRoot\AgenticCommerceProtocol\Controller\Router;

final class RouterTest extends TestCase
{
    /**
     * @dataProvider sessionPathProvider
     */
    #[DataProvider('sessionPathProvider')]
    public function test_checkout_session_paths(string $path, ?string $sessionId, ?string $action): void
    {
        $params = [];
        $request = $this->createRequest($path, $params);
        $factory = $this->createMock(ActionFactory::class);
        $factory->expects($this->once())->method('create')->with(Endpoint::class)
            ->willReturn($this->createMock(ActionInterface::class));

        $this->assertNotNull((new Router($factory))->match($request));
        $this->assertSame($sessionId, $params[Endpoint::PARAM_SESSION_ID]);
        $this->assertSame($action, $params[Endpoint::PARAM_ACTION]);
    }

    public static function sessionPathProvider(): array
    {
        return [
            'collection' => ['/acp/checkout_sessions', null, null],
            'trailing slash' => ['/acp/checkout_sessions/', null, null],
            'one session' => ['/acp/checkout_sessions/cs_abc123', 'cs_abc123', null],
            'complete' => ['/acp/checkout_sessions/cs_abc123/complete', 'cs_abc123', 'complete'],
            'cancel' => ['/acp/checkout_sessions/cs_abc123/cancel', 'cs_abc123', 'cancel'],
        ];
    }

    public function test_mcp_endpoint(): void
    {
        $params = [];
        $factory = $this->createMock(ActionFactory::class);
        $factory->expects($this->once())->method('create')->with(Mcp::class)
            ->willReturn($this->createMock(ActionInterface::class));

        $this->assertNotNull((new Router($factory))->match($this->createRequest('/acp/mcp', $params)));
    }

    public function test_discovery_document(): void
    {
        $params = [];
        $factory = $this->createMock(ActionFactory::class);
        $factory->expects($this->once())->method('create')->with(Discovery::class)
            ->willReturn($this->createMock(ActionInterface::class));

        $this->assertNotNull((new Router($factory))->match($this->createRequest('/.well-known/acp.json', $params)));
    }

    /**
     * @dataProvider otherPathProvider
     */
    #[DataProvider('otherPathProvider')]
    public function test_other_paths_are_left_to_magento(string $path): void
    {
        $params = [];
        $factory = $this->createMock(ActionFactory::class);
        $factory->expects($this->never())->method('create');

        $this->assertNull((new Router($factory))->match($this->createRequest($path, $params)));
    }

    public static function otherPathProvider(): array
    {
        return [
            'product feed' => ['/acp/feed'],
            'unknown action' => ['/acp/checkout_sessions/cs_1/refund'],
            'too deep' => ['/acp/checkout_sessions/cs_1/complete/x'],
            'bad session id' => ['/acp/checkout_sessions/..%2f'],
            'catalog' => ['/blue-mug.html'],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function createRequest(string $path, array &$params): Http
    {
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn($path);
        $request->method('setModuleName')->willReturnSelf();
        $request->method('setControllerName')->willReturnSelf();
        $request->method('setActionName')->willReturnSelf();
        $request->method('setParam')->willReturnCallback(function (string $key, $value) use (&$params, $request) {
            $params[$key] = $value;
            return $request;
        });

        return $request;
    }
}
