<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit;

use PHPUnit\Framework\MockObject\MockObject;

/**
 * Stubs getters on mocks of Magento data objects, whether they are real methods or served by __call.
 */
trait StubsMagicMethods
{
    /** @var \WeakMap<MockObject, array<string, mixed>>|null */
    private ?\WeakMap $magicValues = null;

    private function stub(MockObject $mock, string $method, mixed $value): void
    {
        if (method_exists((string)get_parent_class($mock), $method)) {
            $mock->method($method)->willReturn($value);
            return;
        }

        $this->magicValues ??= new \WeakMap();
        if (!isset($this->magicValues[$mock])) {
            $this->magicValues[$mock] = [];
            $mock->method('__call')->willReturnCallback(
                fn (string $name) => $this->magicValues[$mock][$name] ?? null
            );
        }
        $values = $this->magicValues[$mock];
        $values[$method] = $value;
        $this->magicValues[$mock] = $values;
    }
}
