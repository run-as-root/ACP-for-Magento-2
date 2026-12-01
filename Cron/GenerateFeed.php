<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Cron;

use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Generator\StaticFeedGenerator;

/**
 * Regenerates the feed file of every store view that has the product feed enabled.
 */
class GenerateFeed
{
    public function __construct(
        private readonly StaticFeedGenerator $feedGenerator,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->storeManager->getStores() as $store) {
            $storeId = (int)$store->getId();
            if (!$store->getIsActive() || !$this->config->isEnabled($storeId)) {
                continue;
            }

            try {
                $result = $this->feedGenerator->generate($storeId);
                $this->logger->info('ACP: Feed generated successfully', [
                    'store' => $store->getCode(),
                    'products' => $result['product_count'],
                    'skipped' => $result['skipped'],
                    'size' => $result['file_size'],
                    'path' => $result['relative_path'],
                ]);
            } catch (\Throwable $exception) {
                $this->logger->error('ACP: Feed generation failed', [
                    'store' => $store->getCode(),
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
