<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format;

/**
 * Turns catalog HTML into the plain text the feed expects.
 */
class PlainText
{
    public function clean(?string $html, int $maxLength): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        // Drop script/style blocks and Page Builder / widget directives before stripping tags
        $text = (string)preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        $text = (string)preg_replace('/{{.*?}}/s', ' ', $text);
        $text = (string)preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $maxLength ? rtrim(mb_substr($text, 0, $maxLength)) : $text;
    }
}
