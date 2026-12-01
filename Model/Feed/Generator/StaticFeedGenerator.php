<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Generator;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Format\JsonLines;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\ProductFeedGenerator;

/**
 * Writes the product feed of a store view to a JSON Lines file in var/acp.
 */
class StaticFeedGenerator
{
    private const FEED_DIRECTORY = 'acp';

    public function __construct(
        private readonly ProductFeedGenerator $feedGenerator,
        private readonly Filesystem $filesystem,
        private readonly StoreManagerInterface $storeManager,
        private readonly JsonLines $jsonLines
    ) {
    }

    /**
     * Generate the feed file and return metadata about it
     *
     * @param int $storeId store view to export
     * @param string|null $filename file name inside var/acp, defaults to feed-<store code>.jsonl
     * @return array{product_count: int, skipped: array<string, int>, file_size: string, file_size_bytes: int,
     *     path: string, relative_path: string, generated_at: string}
     * @throws LocalizedException
     */
    public function generate(int $storeId, ?string $filename = null): array
    {
        $filename = $filename ?? $this->getDefaultFilename($storeId);
        if ($filename === '' || basename($filename) !== $filename) {
            throw new LocalizedException(__('The feed file name must not contain a path.'));
        }

        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $directory->create(self::FEED_DIRECTORY);
        $feedPath = self::FEED_DIRECTORY . '/' . $filename;
        $temporaryPath = $feedPath . '.tmp';

        // Write to a temporary file first so a reader never sees a half-written feed
        $stream = $directory->openFile($temporaryPath, 'w');
        try {
            $result = $this->feedGenerator->generate(
                $storeId,
                function (array $row) use ($stream): void {
                    $stream->write($this->jsonLines->encodeRow($row));
                }
            );
        } catch (\Throwable $exception) {
            $stream->close();
            $directory->delete($temporaryPath);
            throw $exception;
        }
        $stream->close();
        $directory->renameFile($temporaryPath, $feedPath);

        $fileSize = (int)($directory->stat($feedPath)['size'] ?? 0);

        return [
            'product_count' => $result->getRowCount(),
            'skipped' => $result->getSkipped(),
            'file_size' => $this->formatBytes($fileSize),
            'file_size_bytes' => $fileSize,
            'path' => $directory->getAbsolutePath($feedPath),
            'relative_path' => $feedPath,
            'generated_at' => date('c'),
        ];
    }

    public function getDefaultFilename(int $storeId): string
    {
        return 'feed-' . $this->storeManager->getStore($storeId)->getCode() . '.jsonl';
    }

    /**
     * Format bytes to human-readable size
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }
}
