<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Feed\Format;

use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\JsonLines;

final class JsonLinesTest extends TestCase
{
    public function test_encodes_one_object_per_line(): void
    {
        $line = (new JsonLines())->encodeRow([
            'item_id' => '0042',
            'url' => 'https://example.com/größe.html',
            'target_countries' => ['DE'],
            'listing_has_variations' => true,
        ]);

        $this->assertSame(
            '{"item_id":"0042","url":"https://example.com/größe.html","target_countries":["DE"],'
            . '"listing_has_variations":true}' . "\n",
            $line
        );
    }

    public function test_invalid_utf8_does_not_break_the_feed(): void
    {
        $line = (new JsonLines())->encodeRow(['title' => "Caf\xE9"]);

        $this->assertSame(1, substr_count($line, "\n"));
        $this->assertIsArray(json_decode($line, true));
    }
}
