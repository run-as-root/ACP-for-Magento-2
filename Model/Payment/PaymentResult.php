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
 * Outcome of a successful charge.
 */
class PaymentResult
{
    /**
     * @param array<string, string> $details shown with the payment in the admin (card brand, last four digits, ...)
     */
    public function __construct(
        public readonly string $transactionId,
        public readonly array $details = []
    ) {
    }
}
