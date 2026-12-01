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
use RunAsRoot\AgenticCommerceProtocol\Model\Payment\HandlerPool;

final class HandlerPoolTest extends TestCase
{
    public function test_only_available_handlers_are_offered(): void
    {
        $pool = new HandlerPool(['a' => $this->createHandler('a', true), 'b' => $this->createHandler('b', false)]);

        $this->assertCount(1, $pool->getAvailable(1));
        $this->assertSame('a', $pool->get('a', 1)?->getId());
        $this->assertNull($pool->get('b', 1));
        $this->assertNull($pool->get('unknown', 1));
    }

    public function test_empty_pool(): void
    {
        $this->assertSame([], (new HandlerPool())->getAvailable(1));
    }

    private function createHandler(string $id, bool $available): HandlerInterface
    {
        $handler = $this->createMock(HandlerInterface::class);
        $handler->method('getId')->willReturn($id);
        $handler->method('isAvailable')->willReturn($available);

        return $handler;
    }
}
