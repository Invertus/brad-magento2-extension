<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

/**
 * Products the catalog check found different and has not sent yet.
 *
 * Not the resend marks: the every-minute sync sends all of those in one push, and BradSearch reads a push of
 * more than 600 products with several requests at once. What is here goes out in small batches instead, see
 * SendCheckedProducts.
 *
 * Also keeps the deletions the check did not trust. They are not sent until someone accepts them.
 */
class CatalogCheckQueue
{
    private const TABLE = 'bradsearch_catalog_check_queue';

    private const BATCH_SIZE = 1000;

    /**
     * The deletion column: a product still in the catalog, a deletion that waits for someone to accept it, and
     * one to send.
     */
    private const NO_DELETION = 0;
    private const HELD = 1;
    private const ALLOWED = 2;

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
        // A forced product stays forced when a later check finds it again.
        $this->write(
            $storeId,
            $productIds,
            (int)$forced,
            self::NO_DELETION,
            $forced ? ['forced', 'token', 'deletion'] : ['token', 'deletion']
        );
    }

    /**
     * @param int $storeId
     * @param int[] $productIds
     * @return void
     */
    public function addDeleted(int $storeId, array $productIds): void
    {
        $this->write($storeId, $productIds, 0, self::ALLOWED, ['token', 'deletion']);
    }

    /**
     * Keep deletions without sending them, even when the product was queued for another change
     *
     * @param int $storeId
     * @param int[] $productIds
     * @return void
     */
    public function hold(int $storeId, array $productIds): void
    {
        $this->write($storeId, $productIds, 0, self::HELD, ['token', 'deletion']);
    }

    /**
     * @param int $storeId
     * @return array<int, bool> product id => whether its deletion is held (true) or on its way (false)
     */
    public function deletions(int $storeId): array
    {
        $connection = $this->resource->getConnection();
        $deletions = [];
        foreach ($connection->fetchPairs(
            $connection->select()
                ->from($this->table(), ['product_id', 'deletion'])
                ->where('store_id = ?', $storeId)
                ->where('deletion IN (?)', [self::HELD, self::ALLOWED])
        ) as $productId => $deletion) {
            $deletions[(int)$productId] = (int)$deletion === self::HELD;
        }

        return $deletions;
    }

    /**
     * @return array{count: int, stores: array<int, int>} How many deletions are held, each counted once though several store
     *         views hold it, and store id => how many it holds
     */
    public function held(): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table(), [])->where('deletion = ?', self::HELD);

        return [
            'count' => (int)$connection->fetchOne(
                (clone $select)->columns(['count' => new Expression('COUNT(DISTINCT product_id)')])
            ),
            'stores' => array_map('intval', $connection->fetchPairs(
                $select->columns(['store_id', 'count' => new Expression('COUNT(*)')])->group('store_id')
            )),
        ];
    }

    /**
     * Send the held deletions
     *
     * @return void
     */
    public function acceptDeletions(): void
    {
        $this->resource->getConnection()->update(
            $this->table(),
            ['deletion' => self::ALLOWED],
            ['deletion = ?' => self::HELD]
        );
    }

    /**
     * Held deletions of products that are in the catalog again
     *
     * @param int $storeId
     * @param int[] $productIds
     * @return void
     */
    public function release(int $storeId, array $productIds): void
    {
        foreach (array_chunk($productIds, self::BATCH_SIZE) as $batch) {
            $this->resource->getConnection()->delete(
                $this->table(),
                ['store_id = ?' => $storeId, 'product_id IN (?)' => $batch, 'deletion = ?' => self::HELD]
            );
        }
    }

    /**
     * @param int $storeId
     * @return int How many rows there were
     */
    public function clear(int $storeId): int
    {
        return $this->resource->getConnection()->delete($this->table(), ['store_id = ?' => $storeId]);
    }

    /**
     * @param int[] $storeIds
     * @return int[] Of these store views, the ones with products to send
     */
    public function waiting(array $storeIds): array
    {
        $connection = $this->resource->getConnection();

        return array_values(array_filter($storeIds, function (int $storeId) use ($connection): bool {
            return $connection->fetchOne(
                $connection->select()
                    ->from($this->table(), ['product_id'])
                    ->where('store_id = ?', $storeId)
                    ->where('deletion IN (?)', [self::NO_DELETION, self::ALLOWED])
                    ->limit(1)
            ) !== false;
        }));
    }

    /**
     * A store view's next products, with the rows the other store views have for the same products
     *
     * @param int $storeId
     * @param int $afterId Go on after this product, and from the start when there is none
     * @param int[] $storeIds Store views BradSearch reads together, $storeId among them
     * @param int $limit
     * @return array<int, array<int, array{forced: bool, deleted: bool, token: string}>> store id => product id => its
     *         mark
     */
    public function next(int $storeId, int $afterId, array $storeIds, int $limit): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), ['product_id'])
            ->where('store_id = ?', $storeId)
            ->where('deletion IN (?)', [self::NO_DELETION, self::ALLOWED])
            ->order('product_id ASC')
            ->limit($limit);
        $productIds = $connection->fetchCol((clone $select)->where('product_id > ?', $afterId));
        if (empty($productIds)) {
            $productIds = $connection->fetchCol($select);
        }
        if (empty($productIds)) {
            return [];
        }

        $next = [];
        foreach ($connection->fetchAll(
            $connection->select()
                ->from($this->table(), ['store_id', 'product_id', 'forced', 'deletion', 'token'])
                ->where('store_id IN (?)', $storeIds)
                ->where('product_id IN (?)', $productIds)
                ->where('deletion IN (?)', [self::NO_DELETION, self::ALLOWED])
                ->order('product_id ASC')
        ) as $row) {
            $next[(int)$row['store_id']][(int)$row['product_id']] = [
                'forced' => (bool)$row['forced'],
                'deleted' => (int)$row['deletion'] === self::ALLOWED,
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
     * @param int $storeId
     * @param int[] $productIds
     * @param int $forced
     * @param int $deletion
     * @param string[] $update Columns to write when the product is queued already
     * @return void
     */
    private function write(int $storeId, array $productIds, int $forced, int $deletion, array $update): void
    {
        // A new token at every mark, so a batch read before it does not remove it.
        $token = bin2hex(random_bytes(16));
        foreach (array_chunk($productIds, self::BATCH_SIZE) as $batch) {
            $this->resource->getConnection()->insertOnDuplicate(
                $this->table(),
                array_map(static function (int $productId) use ($storeId, $forced, $deletion, $token): array {
                    return [
                        'store_id' => $storeId,
                        'product_id' => $productId,
                        'forced' => $forced,
                        'deletion' => $deletion,
                        'token' => $token,
                    ];
                }, $batch),
                $update
            );
        }
    }

    /**
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
