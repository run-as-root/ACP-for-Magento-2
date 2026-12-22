<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Payment;

/**
 * Carries the agent's payment credential from the API request to the payment method while an order is placed.
 *
 * The credential lives in memory only. It is never written to the quote or the order.
 */
class PaymentContext
{
    private ?HandlerInterface $handler = null;
    /** @var array<string, mixed> */
    private array $paymentData = [];
    private ?int $quoteId = null;
    private ?string $chargedTransactionId = null;
    private ?int $approvedTotal = null;

    /**
     * @param array<string, mixed> $paymentData
     * @param int $approvedTotal the most recent total the agent was shown, in minor units; nothing else may be charged
     */
    public function start(int $quoteId, HandlerInterface $handler, array $paymentData, int $approvedTotal): void
    {
        $this->quoteId = $quoteId;
        $this->handler = $handler;
        $this->approvedTotal = $approvedTotal;
        $this->paymentData = $paymentData;
        $this->chargedTransactionId = null;
    }

    public function clear(): void
    {
        $this->quoteId = null;
        $this->handler = null;
        $this->paymentData = [];
        $this->approvedTotal = null;
        $this->chargedTransactionId = null;
    }

    public function isActiveFor(?int $quoteId): bool
    {
        return $this->handler !== null && $quoteId !== null && $this->quoteId === $quoteId;
    }

    public function getHandler(): ?HandlerInterface
    {
        return $this->handler;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPaymentData(): array
    {
        return $this->paymentData;
    }

    public function getApprovedTotal(): ?int
    {
        return $this->approvedTotal;
    }

    public function markCharged(string $transactionId): void
    {
        $this->chargedTransactionId = $transactionId;
    }

    public function getChargedTransactionId(): ?string
    {
        return $this->chargedTransactionId;
    }
}
