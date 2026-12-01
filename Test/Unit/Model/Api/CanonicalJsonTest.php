<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Api;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Api\CanonicalJson;

final class CanonicalJsonTest extends TestCase
{
    public function test_key_order_does_not_matter(): void
    {
        $this->assertSame($this->hash('{"a":1,"b":{"c":2,"d":3}}'), $this->hash('{"b":{"d":3,"c":2},"a":1}'));
    }

    public function test_array_order_matters(): void
    {
        $this->assertNotSame($this->hash('{"a":[1,2]}'), $this->hash('{"a":[2,1]}'));
    }

    public function test_null_differs_from_absent(): void
    {
        $this->assertNotSame($this->hash('{"a":1,"b":null}'), $this->hash('{"a":1}'));
    }

    public function test_trailing_zeros_do_not_matter(): void
    {
        $this->assertSame($this->hash('{"quantity":1.0}'), $this->hash('{"quantity":1}'));
        $this->assertNotSame($this->hash('{"quantity":1.5}'), $this->hash('{"quantity":1}'));
    }

    public function test_empty_bodies_are_equal(): void
    {
        $this->assertSame((new CanonicalJson())->hash([]), (new CanonicalJson())->hash([]));
    }

    private function hash(string $json): string
    {
        return (new CanonicalJson())->hash(json_decode($json, true));
    }
}
