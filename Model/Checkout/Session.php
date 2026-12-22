<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Checkout;

/**
 * A checkout session: the link between the agent's session id, the quote and the order.
 */
class Session
{
    public const STATUS_OPEN = 'open';
    public const STATUS_IN_PROGRESS = 'complete_in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELED = 'canceled';

    /**
     * @param array<string, mixed> $data what the agent sent and Magento does not store on the quote
     * @param string|null $shownOffer the offer in the last session object the agent got, see Offer
     */
    public function __construct(
        public string $publicId,
        public int $storeId,
        public string $status = self::STATUS_OPEN,
        public ?int $quoteId = null,
        public ?int $orderId = null,
        public array $data = [],
        public ?string $expiresAt = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public ?int $entityId = null,
        public ?string $lastWebhookHash = null,
        public ?string $shownOffer = null
    ) {
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_OPEN
            && $this->expiresAt !== null
            && strtotime($this->expiresAt . ' UTC') < time();
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN && !$this->isExpired();
    }
}
