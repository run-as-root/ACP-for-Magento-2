<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Mcp;

use PHPUnit\Framework\TestCase;

/**
 * Guards the generated etc/mcp/tools.json: every tool is self-contained.
 */
final class ToolFileTest extends TestCase
{
    public function test_five_self_contained_tools(): void
    {
        $document = json_decode((string)file_get_contents(__DIR__ . '/../../../../etc/mcp/tools.json'), true);
        $names = array_column($document['tools'], 'name');

        $this->assertSame([
            'create_checkout_session',
            'get_checkout_session',
            'update_checkout_session',
            'complete_checkout_session',
            'cancel_checkout_session',
        ], $names);

        foreach ($document['tools'] as $tool) {
            $schema = $tool['inputSchema'];
            $this->assertSame('object', $schema['type']);
            $this->assertContains('meta', $schema['required']);
            $this->assertSame(['api_version'], $schema['properties']['meta']['required']);

            preg_match_all('/"\$ref":"([^"]+)"/', (string)json_encode($schema, JSON_UNESCAPED_SLASHES), $matches);
            foreach (array_unique($matches[1]) as $reference) {
                $this->assertStringStartsWith('#/$defs/', $reference, $tool['name']);
                $this->assertArrayHasKey(substr($reference, 8), $schema['$defs'], $tool['name']);
            }
        }
    }
}
