<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Test\Unit\Model\Config\Source;

use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\DataObject;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\AgenticCommerceProtocol\Model\Config\Source\Categories;

class CategoriesTest extends TestCase
{
    private const INDENT = "\u{00A0}\u{00A0}\u{00A0}\u{00A0}";

    /**
     * @var CollectionFactory&MockObject
     */
    private CollectionFactory $collectionFactory;

    /**
     * @var Collection&MockObject
     */
    private Collection $collection;

    protected function setUp(): void
    {
        $this->collection = $this->createMock(Collection::class);
        $this->collection->method('setStoreId')->willReturnSelf();
        $this->collection->method('addAttributeToSelect')->willReturnSelf();
        $this->collection->method('addAttributeToFilter')->willReturnSelf();
        $this->collection->method('setOrder')->willReturnSelf();

        $this->collectionFactory = $this->createMock(CollectionFactory::class);
        $this->collectionFactory->method('create')->willReturn($this->collection);
    }

    public function testToOptionArrayReturnsTreeDepthFirstAndIndentedByLevel(): void
    {
        // Ordered by position, as the collection returns them (children of different parents interleave)
        $this->givenCategories([
            $this->category(2, 1, 1, 'Default Category'),
            $this->category(3, 2, 2, 'Men'),
            $this->category(5, 3, 3, 'Tops'),
            $this->category(4, 2, 2, 'Women'),
            $this->category(6, 1, 1, 'Second Root'),
        ]);

        $result = (new Categories($this->collectionFactory))->toOptionArray();

        $this->assertSame(
            [
                ['value' => '2', 'label' => 'Default Category'],
                ['value' => '3', 'label' => self::INDENT . 'Men'],
                ['value' => '5', 'label' => self::INDENT . self::INDENT . 'Tops'],
                ['value' => '4', 'label' => self::INDENT . 'Women'],
                ['value' => '6', 'label' => 'Second Root'],
            ],
            $result
        );
    }

    public function testToOptionArrayExcludesTreeRootAndUsesASingleQuery(): void
    {
        $this->collection->expects($this->once())
            ->method('addAttributeToFilter')
            ->with('level', ['gt' => 0])
            ->willReturnSelf();
        $this->collectionFactory->expects($this->once())->method('create');
        $this->givenCategories([$this->category(2, 1, 1, 'Default Category')]);

        $source = new Categories($this->collectionFactory);
        $source->toOptionArray();
        $result = $source->toOptionArray();

        $this->assertSame([['value' => '2', 'label' => 'Default Category']], $result);
    }

    public function testToOptionArrayReturnsEmptyArrayWithoutCategories(): void
    {
        $this->givenCategories([]);

        $this->assertSame([], (new Categories($this->collectionFactory))->toOptionArray());
    }

    /**
     * @param DataObject[] $categories
     */
    private function givenCategories(array $categories): void
    {
        $this->collection->method('getIterator')->willReturn(new \ArrayIterator($categories));
    }

    private function category(int $id, int $parentId, int $level, string $name): DataObject
    {
        return new DataObject(['id' => $id, 'parent_id' => $parentId, 'level' => $level, 'name' => $name]);
    }
}
