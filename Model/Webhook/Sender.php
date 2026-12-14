<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Webhook;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Render\OrderRenderer;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession as SessionResource;

/**
 * Sends the queued order events. Each event carries the full, current order.
 */
class Sender
{
    private const TIMEOUT_SECONDS = 10;
    private const BATCH_SIZE = 50;

    public function __construct(
        private readonly Queue $queue,
        private readonly Config $config,
        private readonly Signer $signer,
        private readonly CurlFactory $curlFactory,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SessionResource $sessionResource,
        private readonly OrderRenderer $orderRenderer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function sendDue(): int
    {
        $sent = 0;
        foreach ($this->queue->fetchDue(self::BATCH_SIZE) as $event) {
            $eventId = (int)$event['event_id'];
            try {
                $this->send($event);
                $this->queue->markSent($eventId);
                $sent++;
            } catch (\Throwable $exception) {
                $this->queue->markFailed($eventId, (int)$event['attempts'] + 1, $exception->getMessage());
                $this->logger->warning('ACP: webhook could not be delivered', [
                    'event_id' => $eventId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function send(array $event): void
    {
        $storeId = (int)$event['store_id'];
        $session = $this->sessionResource->loadByOrderId((int)$event['order_id']);
        if ($session === null || !$this->config->isWebhookEnabled($storeId)) {
            return;
        }
        try {
            /** @var \Magento\Sales\Model\Order $order */
            $order = $this->orderRepository->get((int)$event['order_id']);
        } catch (NoSuchEntityException) {
            return;
        }

        $data = $this->orderRenderer->render($order, $session);
        $hash = hash('sha256', (string)json_encode($data));
        if ($event['event_type'] === Queue::EVENT_ORDER_UPDATE && $hash === $session->lastWebhookHash) {
            // The order was saved, but nothing the agent sees has changed.
            return;
        }

        $body = (string)json_encode(
            ['type' => $event['event_type'], 'data' => $data],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $url = (string)$this->config->getWebhookUrl($storeId);
        $curl = $this->curlFactory->create();
        $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
        $curl->setTimeout(self::TIMEOUT_SECONDS);
        $curl->setHeaders([
            'Content-Type' => 'application/json',
            'Merchant-Signature' => $this->signer->sign(
                $body,
                (string)$this->config->getWebhookSecret($storeId),
                time()
            ),
            'Request-Id' => 'acp_event_' . $event['event_id'],
            'User-Agent' => 'run-as-root-acp-magento',
        ]);
        $curl->post($url, $body);

        $status = (int)$curl->getStatus();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException(sprintf('Webhook receiver answered with HTTP %d.', $status));
        }

        $session->lastWebhookHash = $hash;
        $this->sessionResource->save($session);
    }
}
