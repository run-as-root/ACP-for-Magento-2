<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Mcp;

use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader;

/**
 * The MCP tools of the protocol's checkout binding, read from etc/mcp/tools.json.
 *
 * That file is generated from the protocol's OpenRPC document by dev/build-mcp-tools.py.
 */
class ToolCatalog
{
    private const MODULE = 'RunAsRoot_AgenticCommerceProtocol';

    /** @var array<int, \stdClass>|null */
    private ?array $tools = null;

    public function __construct(
        private readonly Reader $moduleReader,
        private readonly File $file
    ) {
    }

    /**
     * Tool definitions as objects, so empty JSON objects in the schemas survive re-encoding.
     *
     * @return array<int, \stdClass>
     */
    public function getTools(): array
    {
        if ($this->tools === null) {
            $path = $this->moduleReader->getModuleDir(Dir::MODULE_ETC_DIR, self::MODULE) . '/mcp/tools.json';
            $document = json_decode($this->file->fileGetContents($path), false, 512, JSON_THROW_ON_ERROR);
            $this->tools = $document->tools;
        }

        return $this->tools;
    }
}
