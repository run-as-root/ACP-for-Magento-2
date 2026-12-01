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
 * Encodes feed rows as JSON Lines: one JSON object per line.
 */
class JsonLines
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_THROW_ON_ERROR;

    /**
     * @param array<string, mixed> $row
     */
    public function encodeRow(array $row): string
    {
        return json_encode($row, self::FLAGS) . "\n";
    }
}
