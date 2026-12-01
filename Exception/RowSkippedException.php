<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Exception;

/**
 * A product cannot be exported because the feed would reject its row.
 */
class RowSkippedException extends \RuntimeException
{
    public const REASON_MISSING_IMAGE = 'missing image';
    public const REASON_MISSING_PRICE = 'missing price';
    public const REASON_MISSING_TITLE = 'missing title';
    public const REASON_UNSUPPORTED_TYPE = 'unsupported product type';
    public const REASON_NO_VARIANTS = 'configurable product without enabled variants';
    public const REASON_SEARCH_DISABLED = 'agentic search disabled on the product';
}
