<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Model\Feed\Provider;

use Magento\Framework\App\ResourceConnection;

/**
 * Reads review summaries for a batch of products.
 *
 * Reads the summary table directly so the module keeps working when Magento_Review is not installed.
 */
class ReviewSummaryProvider
{
    private const TABLE = 'review_entity_summary';
    private const PRODUCT_ENTITY_TYPE = 1;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int[] $productIds
     * @return array<int, array{count: int, rating: string}> keyed by product ID, only products with reviews
     */
    public function getSummaries(array $productIds, int $storeId): array
    {
        if ($productIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);
        if (!$connection->isTableExists($table)) {
            return [];
        }

        $select = $connection->select()
            ->from($table, ['entity_pk_value', 'reviews_count', 'rating_summary'])
            ->where('entity_pk_value IN (?)', $productIds, \Zend_Db::INT_TYPE)
            ->where('entity_type = ?', self::PRODUCT_ENTITY_TYPE)
            ->where('store_id = ?', $storeId)
            ->where('reviews_count > 0');

        $summaries = [];
        foreach ($connection->fetchAll($select) as $row) {
            $summaries[(int)$row['entity_pk_value']] = [
                'count' => (int)$row['reviews_count'],
                // rating_summary is a percentage, the feed wants 0 to 5 with two decimals
                'rating' => number_format((float)$row['rating_summary'] / 20, 2, '.', ''),
            ];
        }

        return $summaries;
    }
}
