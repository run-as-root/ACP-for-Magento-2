<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Checkout;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Checkout\Session;

final class SessionTest extends TestCase
{
    public function test_open_session_expires(): void
    {
        $session = new Session('cs_1', 1);
        $session->expiresAt = gmdate('Y-m-d H:i:s', time() - 60);

        $this->assertTrue($session->isExpired());
        $this->assertFalse($session->isOpen());
    }

    public function test_session_within_its_lifetime_is_open(): void
    {
        $session = new Session('cs_1', 1);
        $session->expiresAt = gmdate('Y-m-d H:i:s', time() + 60);

        $this->assertFalse($session->isExpired());
        $this->assertTrue($session->isOpen());
    }

    public function test_completed_session_never_expires(): void
    {
        $session = new Session('cs_1', 1, Session::STATUS_COMPLETED);
        $session->expiresAt = gmdate('Y-m-d H:i:s', time() - 60);

        $this->assertFalse($session->isExpired());
        $this->assertFalse($session->isOpen());
    }
}
