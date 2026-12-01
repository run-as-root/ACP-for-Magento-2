<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Data;

/**
 * Outcome of a feed run.
 */
class FeedResult
{
    private int $rowCount = 0;

    /** @var array<string, int> */
    private array $skipped = [];

    public function addRow(): void
    {
        $this->rowCount++;
    }

    public function addSkipped(string $reason): void
    {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + 1;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    /**
     * @return array<string, int> number of products left out, by reason
     */
    public function getSkipped(): array
    {
        return $this->skipped;
    }
}
