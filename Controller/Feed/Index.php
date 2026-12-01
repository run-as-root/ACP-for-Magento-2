<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Controller\Feed;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Cache\Type\ProductFeed as FeedCache;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\JsonLines;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\ProductFeedGenerator;

/**
 * Serves the product feed of the current store view as JSON Lines.
 */
class Index implements HttpGetActionInterface
{
    private const CACHE_LIFETIME = 3600;
    private const CONTENT_TYPE = 'application/x-ndjson; charset=utf-8';

    public function __construct(
        private readonly RawFactory $rawFactory,
        private readonly ProductFeedGenerator $feedGenerator,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly FeedCache $cache,
        private readonly StateInterface $cacheState,
        private readonly JsonLines $jsonLines,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        $result = $this->rawFactory->create();
        $storeId = (int)$this->storeManager->getStore()->getId();

        if (!$this->config->isEnabled($storeId)) {
            return $result->setHttpResponseCode(404)
                ->setHeader('Content-Type', 'text/plain; charset=utf-8', true)
                ->setContents('Product feed is disabled');
        }

        try {
            $feed = $this->getFeed($storeId);
        } catch (LocalizedException $exception) {
            $this->logger->error('ACP: product feed is not configured', ['error' => $exception->getMessage()]);
            return $this->buildErrorResult($result);
        } catch (\Throwable $exception) {
            $this->logger->critical('ACP: product feed generation failed', ['exception' => $exception]);
            return $this->buildErrorResult($result);
        }

        return $result->setHeader('Content-Type', self::CONTENT_TYPE, true)->setContents($feed);
    }

    private function getFeed(int $storeId): string
    {
        $useCache = $this->cacheState->isEnabled(FeedCache::TYPE_IDENTIFIER);
        $cacheKey = FeedCache::TYPE_IDENTIFIER . '_store_' . $storeId;

        if ($useCache) {
            $cached = $this->cache->load($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $feed = '';
        $this->feedGenerator->generate(
            $storeId,
            function (array $row) use (&$feed): void {
                $feed .= $this->jsonLines->encodeRow($row);
            }
        );

        if ($useCache && $feed !== '') {
            $this->cache->save($feed, $cacheKey, [FeedCache::CACHE_TAG], self::CACHE_LIFETIME);
        }

        return $feed;
    }

    private function buildErrorResult(Raw $result): Raw
    {
        return $result->setHttpResponseCode(500)
            ->setHeader('Content-Type', 'text/plain; charset=utf-8', true)
            ->setContents('Failed to generate product feed');
    }
}
