<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Cron;

use RunAsRoot\AgenticCommerceProtocol\Model\Webhook\Sender;

/**
 * Delivers queued order webhooks.
 */
class SendWebhooks
{
    public function __construct(
        private readonly Sender $sender
    ) {
    }

    public function execute(): void
    {
        $this->sender->sendDue();
    }
}
