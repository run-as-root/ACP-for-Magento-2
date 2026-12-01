<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Provider;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;

/**
 * Resolves category paths ("Apparel > Shoes") with one query per store.
 */
class CategoryPathProvider
{
    private const SEPARATOR = ' > ';

    /** @var array<int, array<int, array{level: int, path: string}>> */
    private array $pathsByStore = [];

    public function __construct(
        private readonly CollectionFactory $categoryCollectionFactory
    ) {
    }

    /**
     * Path of the most specific category the product is assigned to.
     *
     * @param int[] $categoryIds
     */
    public function getDeepestPath(array $categoryIds, int $storeId): ?string
    {
        $paths = $this->getPaths($storeId);
        $best = null;
        foreach ($categoryIds as $categoryId) {
            $candidate = $paths[(int)$categoryId] ?? null;
            if ($candidate !== null && ($best === null || $candidate['level'] > $best['level'])) {
                $best = $candidate;
            }
        }

        return $best['path'] ?? null;
    }

    /**
     * @return array<int, array{level: int, path: string}>
     */
    private function getPaths(int $storeId): array
    {
        if (isset($this->pathsByStore[$storeId])) {
            return $this->pathsByStore[$storeId];
        }

        $collection = $this->categoryCollectionFactory->create();
        $collection->setStoreId($storeId)
            ->addAttributeToSelect('name')
            ->addAttributeToFilter('is_active', ['eq' => 1])
            ->addAttributeToFilter('level', ['gt' => 1]);

        $names = [];
        $idPaths = [];
        foreach ($collection as $category) {
            $names[(int)$category->getId()] = trim((string)$category->getName());
            $idPaths[(int)$category->getId()] = (string)$category->getPath();
        }

        $paths = [];
        foreach ($idPaths as $categoryId => $idPath) {
            // Path looks like 1/2/5/12: skip the tree root and the store root category
            $parts = [];
            foreach (array_slice(explode('/', $idPath), 2) as $pathId) {
                if (!isset($names[(int)$pathId]) || $names[(int)$pathId] === '') {
                    continue 2;
                }
                $parts[] = $names[(int)$pathId];
            }
            if ($parts !== []) {
                $paths[$categoryId] = ['level' => count($parts), 'path' => implode(self::SEPARATOR, $parts)];
            }
        }

        return $this->pathsByStore[$storeId] = $paths;
    }
}
