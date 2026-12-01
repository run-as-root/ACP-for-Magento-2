<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Controller;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;
use RunAsRoot\AgenticCommerceProtocol\Controller\Api\Endpoint;
use RunAsRoot\AgenticCommerceProtocol\Controller\Discovery\Index as Discovery;
use RunAsRoot\AgenticCommerceProtocol\Controller\Mcp\Index as Mcp;

/**
 * Routes the protocol's REST paths, which do not fit Magento's module/controller/action scheme:
 *   acp/checkout_sessions[/{id}[/complete|/cancel]],  acp/mcp  and  .well-known/acp.json
 */
class Router implements RouterInterface
{
    public const API_PATH = 'acp';
    public const MCP_PATH = 'acp/mcp';
    private const SESSION_PATTERN = '#^acp/checkout_sessions(?:/([A-Za-z0-9_-]{1,64})(?:/(complete|cancel))?)?$#';

    public function __construct(
        private readonly ActionFactory $actionFactory
    ) {
    }

    public function match(RequestInterface $request): ?ActionInterface
    {
        $path = trim((string)$request->getPathInfo(), '/');

        if ($path === '.well-known/acp.json') {
            $request->setModuleName('acp')->setControllerName('discovery')->setActionName('index');

            return $this->actionFactory->create(Discovery::class);
        }

        if ($path === self::MCP_PATH) {
            $request->setModuleName('acp')->setControllerName('mcp')->setActionName('index');

            return $this->actionFactory->create(Mcp::class);
        }

        if (preg_match(self::SESSION_PATTERN, $path, $matches) !== 1) {
            return null;
        }

        $request->setModuleName('acp')->setControllerName('api')->setActionName('endpoint');
        $request->setParam(Endpoint::PARAM_SESSION_ID, $matches[1] ?? null);
        $request->setParam(Endpoint::PARAM_ACTION, $matches[2] ?? null);

        return $this->actionFactory->create(Endpoint::class);
    }
}
