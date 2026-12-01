<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Cron;

use RunAsRoot\AgenticCommerceProtocol\Model\Api\Idempotency;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Config;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\CheckoutSession;
use RunAsRoot\AgenticCommerceProtocol\Model\ResourceModel\IdempotencyKey;
use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Queue;

/**
 * Removes abandoned sessions, expired idempotency keys and old webhook records.
 * Sessions that became an order are kept, because webhooks need them, but lose the buyer's data.
 */
class Cleanup
{
    public function __construct(
        private readonly CheckoutSession $sessionResource,
        private readonly IdempotencyKey $idempotencyResource,
        private readonly Queue $webhookQueue,
        private readonly Config $config
    ) {
    }

    public function execute(): void
    {
        $before = gmdate('Y-m-d H:i:s', time() - $this->config->getRetentionDays() * 86400);

        $this->sessionResource->deleteAbandonedBefore($before);
        $this->sessionResource->anonymizeCompletedBefore($before);
        $this->webhookQueue->deleteOlderThan($before);
        $this->idempotencyResource->deleteOlderThan(2 * Idempotency::RETENTION_SECONDS);
    }
}
