<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\ResourceConnection;

/**
 * Products the nightly catalog check found different, waiting to be sent in small batches.
 *
 * Not bradsearch_resend_product: the every-minute sync sends all of that table in one push, and BradSearch
 * reads a large push back with several requests at once.
 */
class CatalogCheckQueue
{
    private const TABLE = 'bradsearch_catalog_check_queue';

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * @param int $storeId
     * @param int[] $productIds
     * @param bool $forced Send whatever the product's hash says: what changed is not in the hash
     * @return void
     */
    public function add(int $storeId, array $productIds, bool $forced = false): void
    {
        if (empty($productIds)) {
            return;
        }

        // A new token at every mark, so a batch read before it does not remove it.
        $token = bin2hex(random_bytes(16));
        $rows = [];
        foreach ($productIds as $productId) {
            $rows[] = ['store_id' => $storeId, 'product_id' => $productId, 'forced' => (int)$forced, 'token' => $token];
        }
        // A forced product stays forced when a later check finds it again.
        $this->resource->getConnection()->insertOnDuplicate(
            $this->table(),
            $rows,
            $forced ? ['forced', 'token'] : ['token']
        );
    }

    /**
     * @param int[] $storeIds
     * @return int|null First of these store views with products waiting
     */
    public function firstStore(array $storeIds): ?int
    {
        if (empty($storeIds)) {
            return null;
        }

        $connection = $this->resource->getConnection();
        $storeId = $connection->fetchOne(
            $connection->select()
                ->from($this->table(), ['store_id'])
                ->where('store_id IN (?)', $storeIds)
                ->order('store_id ASC')
                ->limit(1)
        );

        return $storeId === false ? null : (int)$storeId;
    }

    /**
     * The first store view's next products, with the rows the other store views have for the same products
     *
     * @param int $storeId
     * @param int[] $storeIds Store views BradSearch reads together, $storeId among them
     * @param int $limit
     * @return array<int, array<int, array{forced: bool, token: string}>> store id => product id => its mark
     */
    public function next(int $storeId, array $storeIds, int $limit): array
    {
        $connection = $this->resource->getConnection();
        $productIds = $connection->fetchCol(
            $connection->select()
                ->from($this->table(), ['product_id'])
                ->where('store_id = ?', $storeId)
                ->order('product_id ASC')
                ->limit($limit)
        );
        if (empty($productIds)) {
            return [];
        }

        $next = [];
        foreach ($connection->fetchAll(
            $connection->select()
                ->from($this->table(), ['store_id', 'product_id', 'forced', 'token'])
                ->where('store_id IN (?)', $storeIds)
                ->where('product_id IN (?)', $productIds)
        ) as $row) {
            $next[(int)$row['store_id']][(int)$row['product_id']] = [
                'forced' => (bool)$row['forced'],
                'token' => (string)$row['token'],
            ];
        }

        return $next;
    }

    /**
     * @param int[] $storeIds
     * @param int[] $productIds
     * @param string[] $tokens Of the marks that were read: a newer mark stays
     * @return void
     */
    public function remove(array $storeIds, array $productIds, array $tokens): void
    {
        $this->resource->getConnection()->delete(
            $this->table(),
            ['store_id IN (?)' => $storeIds, 'product_id IN (?)' => $productIds, 'token IN (?)' => $tokens]
        );
    }

    /**
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
