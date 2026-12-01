<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Payment;

use Magento\Sales\Model\Order;
use RunAsRoot\AgenticCommerceProtocol\Exception\PaymentDeclinedException;

/**
 * A payment handler: one way of turning the credential an agent delivers into money.
 *
 * Add your own by registering it in the `handlers` argument of HandlerPool in di.xml.
 */
interface HandlerInterface
{
    /**
     * The id agents send back as `payment_data.handler_id`.
     */
    public function getId(): string;

    public function isAvailable(int $storeId): bool;

    /**
     * The handler object advertised in `capabilities.payment.handlers`.
     *
     * @return array<string, mixed>
     */
    public function describe(int $storeId, string $currencyCode): array;

    /**
     * Charges the order's grand total, in the order currency.
     *
     * @param array<string, mixed> $paymentData as returned by RequestParser::paymentData()
     * @throws PaymentDeclinedException
     */
    public function charge(Order $order, array $paymentData): PaymentResult;

    /**
     * Gives the money back. Called when the order could not be saved after a successful charge.
     */
    public function refund(string $transactionId, int $storeId): void;
}
