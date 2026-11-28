<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Config\Source;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Store\Model\Store;

/**
 * Category tree for the product feed category filter
 *
 * Loads all categories with a single collection query and returns them depth-first, indented by level.
 */
class Categories implements OptionSourceInterface
{
    /**
     * Non-breaking spaces, so browsers do not collapse the indentation inside <option> labels
     */
    private const INDENT = "\u{00A0}\u{00A0}\u{00A0}\u{00A0}";

    /**
     * @var array<int, array{value: string, label: string}>|null
     */
    private ?array $options = null;

    /**
     * @param CollectionFactory $categoryCollectionFactory
     */
    public function __construct(
        private readonly CollectionFactory $categoryCollectionFactory
    ) {
    }

    /**
     * Get all categories (except the invisible tree root) as indented options
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        if ($this->options === null) {
            $collection = $this->categoryCollectionFactory->create();
            $collection->setStoreId(Store::DEFAULT_STORE_ID)
                ->addAttributeToSelect('name')
                ->addAttributeToFilter('level', ['gt' => 0])
                ->setOrder('position', 'ASC');

            $childrenByParent = [];
            foreach ($collection as $category) {
                $childrenByParent[(int)$category->getParentId()][] = $category;
            }

            $this->options = [];
            $this->addChildren($childrenByParent, Category::TREE_ROOT_ID);
        }

        return $this->options;
    }

    /**
     * Append the children of the given category, depth-first
     *
     * @param Category[][] $childrenByParent
     * @param int $parentId
     * @return void
     */
    private function addChildren(array $childrenByParent, int $parentId): void
    {
        foreach ($childrenByParent[$parentId] ?? [] as $category) {
            $this->options[] = [
                'value' => (string)$category->getId(),
                'label' => str_repeat(self::INDENT, max(0, (int)$category->getLevel() - 1)) . $category->getName(),
            ];
            $this->addChildren($childrenByParent, (int)$category->getId());
        }
    }
}
