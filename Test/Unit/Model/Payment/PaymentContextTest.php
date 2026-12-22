<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Payment;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\PaymentContext;

final class PaymentContextTest extends TestCase
{
    public function test_context_is_bound_to_one_quote(): void
    {
        $context = new PaymentContext();
        $this->assertFalse($context->isActiveFor(5));

        $context->start(5, $this->createMock(HandlerInterface::class), ['token' => 'spt_123'], 5760);

        $this->assertTrue($context->isActiveFor(5));
        $this->assertFalse($context->isActiveFor(6));
        $this->assertFalse($context->isActiveFor(null));
        $this->assertSame('spt_123', $context->getPaymentData()['token']);
        $this->assertSame(5760, $context->getApprovedTotal());
    }

    public function test_clear_forgets_the_credential(): void
    {
        $context = new PaymentContext();
        $context->start(5, $this->createMock(HandlerInterface::class), ['token' => 'spt_123'], 5760);
        $context->markCharged('pi_1');
        $context->clear();

        $this->assertFalse($context->isActiveFor(5));
        $this->assertSame([], $context->getPaymentData());
        $this->assertNull($context->getHandler());
        $this->assertNull($context->getApprovedTotal());
        $this->assertNull($context->getChargedTransactionId());
    }
}
