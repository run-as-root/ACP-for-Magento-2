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
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\PlainText;

final class PlainTextTest extends TestCase
{
    public function test_strips_markup_and_collapses_whitespace(): void
    {
        $html = "<style>.a{color:red}</style><p>Soft &amp; warm</p>\n<ul><li>One</li><li>Two</li></ul>"
            . '{{widget type="Foo"}}<script>alert(1)</script>';

        $this->assertSame('Soft & warm One Two', (new PlainText())->clean($html, 5000));
    }

    public function test_limits_length_on_characters_not_bytes(): void
    {
        $this->assertSame('Größ', (new PlainText())->clean('Größe XL', 4));
    }

    public function test_empty_input_gives_empty_string(): void
    {
        $this->assertSame('', (new PlainText())->clean(null, 100));
        $this->assertSame('', (new PlainText())->clean('<p> </p>', 100));
    }
}
