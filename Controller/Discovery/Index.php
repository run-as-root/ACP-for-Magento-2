<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Controller\Discovery;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\AgenticCommerceProtocol\Controller\Router;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;

/**
 * The public discovery document at /.well-known/acp.json.
 */
class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly RawFactory $rawFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config
    ) {
    }

    public function execute(): ResultInterface
    {
        $result = $this->rawFactory->create();
        $result->setHeader('Content-Type', 'application/json', true);
        $store = $this->storeManager->getStore();
        $storeId = (int)$store->getId();

        if (!$this->config->isEnabled($storeId)) {
            return $result->setHttpResponseCode(404)->setContents('{}');
        }

        $document = [
            'protocol' => [
                'name' => 'acp',
                'version' => Config::API_VERSION,
                'supported_versions' => Config::SUPPORTED_VERSIONS,
            ],
            'api_base_url' => rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/') . '/' . Router::API_PATH,
            'transports' => $this->config->isMcpEnabled($storeId) ? ['rest', 'mcp'] : ['rest'],
            'capabilities' => [
                'services' => ['checkout'],
                'extensions' => [['name' => 'discount']],
                'supported_currencies' => [strtolower((string)$store->getDefaultCurrencyCode())],
            ],
        ];

        $result->setHeader('Cache-Control', 'public, max-age=3600', true);

        return $result->setContents((string)json_encode($document, JSON_UNESCAPED_SLASHES));
    }
}
