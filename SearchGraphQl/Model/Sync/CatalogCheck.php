<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Compares the whole catalog with what BradSearch was last told, through the same hashes as the real-time
 * sync. Finds what never reached a changelog: rows written straight to the database with triggers off,
 * a missed change, a product deleted without a notification.
 *
 * Reads tables only, 1,000 products at a time with a pause in between. No product is loaded.
 */
class CatalogCheck
{
    private const STATE_TABLE = 'bradsearch_product_state';

    private const GROUP_SIZE = 1000;

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @var ChangeFilter
     */
    private ChangeFilter $changeFilter;

    /**
     * @var CatalogCheckQueue
     */
    private CatalogCheckQueue $queue;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var int
     */
    private int $pauseMilliseconds;

    /**
     * @param ResourceConnection $resource
     * @param ChangeFilter $changeFilter
     * @param CatalogCheckQueue $queue
     * @param LoggerInterface $logger
     * @param int $pauseMilliseconds Between two groups of products
     */
    public function __construct(
        ResourceConnection $resource,
        ChangeFilter $changeFilter,
        CatalogCheckQueue $queue,
        LoggerInterface $logger,
        int $pauseMilliseconds = 500
    ) {
        $this->resource = $resource;
        $this->changeFilter = $changeFilter;
        $this->queue = $queue;
        $this->logger = $logger;
        $this->pauseMilliseconds = $pauseMilliseconds;
    }

    /**
     * Find the products that differ, and queue them in the store views that send
     *
     * @param int[] $storeIds Every store view to check
     * @param int[] $sendStoreIds Of them, the ones whose differences are queued
     * @param int[] $forcedStoreIds Of them, the ones to queue whole: a store-wide setting changed
     * @return array<int, array{checked: int, different: int, no_stored_hash: int, deleted: int, failed: int}>
     */
    public function check(array $storeIds, array $sendStoreIds, array $forcedStoreIds): array
    {
        $send = array_flip($sendStoreIds);
        $forced = array_flip($forcedStoreIds);

        return $this->walk(
            $storeIds,
            function (int $storeId, array $result, array $inCatalog) use ($send, $forced): void {
                if (isset($send[$storeId])) {
                    $this->queue->add($storeId, $result['changed']);
                }
                if (isset($forced[$storeId])) {
                    $this->queue->add($storeId, $inCatalog, true);
                }
            }
        );
    }

    /**
     * Record the catalog as it is now as what BradSearch holds, and send nothing.
     *
     * Right only when a full sync starts afterwards: it reads everything this skips.
     *
     * @param int[] $storeIds
     * @return array<int, array{checked: int, different: int, no_stored_hash: int, deleted: int, failed: int}>
     */
    public function baseline(array $storeIds): array
    {
        return $this->walk($storeIds, function (int $storeId, array $result): void {
            $this->changeFilter->store($result['hashes'], $storeId);
        });
    }

    /**
     * @param int[] $storeIds
     * @param callable $handle Called per group and store view: store id, the filter's result, the ids in the catalog
     * @return array<int, array{checked: int, different: int, no_stored_hash: int, deleted: int, failed: int}>
     */
    private function walk(array $storeIds, callable $handle): array
    {
        $counts = array_fill_keys($storeIds, [
            'checked' => 0, 'different' => 0, 'no_stored_hash' => 0, 'deleted' => 0, 'failed' => 0,
        ]);
        $lastId = 0;
        while (true) {
            [$productIds, $inCatalog, $stored] = $this->group($storeIds, $lastId);
            if (empty($productIds)) {
                return $counts;
            }
            $lastId = end($productIds);

            try {
                $results = $this->changeFilter->filter(array_fill_keys($storeIds, $productIds));
                foreach ($storeIds as $storeId) {
                    // An id only another store view has a hash for was never in this one's index.
                    $own = array_filter($productIds, static function (int $id) use ($inCatalog, $stored, $storeId): bool {
                        return isset($inCatalog[$id]) || isset($stored[$storeId][$id]);
                    });
                    $result = $results[$storeId];
                    $result['changed'] = array_values(array_intersect($result['changed'], $own));
                    $result['hashes'] = array_intersect_key($result['hashes'], array_flip($own));
                    $handle($storeId, $result, array_values(array_intersect($own, array_keys($inCatalog))));

                    $changed = array_flip($result['changed']);
                    $counts[$storeId]['checked'] += count($own);
                    $counts[$storeId]['different'] += count($changed);
                    $counts[$storeId]['no_stored_hash'] += count(array_diff_key($changed, $stored[$storeId] ?? []));
                    $counts[$storeId]['deleted'] += count(array_diff_key($changed, $inCatalog));
                }
            } catch (\Throwable $e) {
                foreach ($storeIds as $storeId) {
                    $counts[$storeId]['failed'] += count($productIds);
                }
                $this->logger->error('BradSearch Catalog check: A group of products could not be checked', [
                    'from_id' => $productIds[0],
                    'to_id' => $lastId,
                    'error' => $e->getMessage()
                ]);
            }

            usleep($this->pauseMilliseconds * 1000);
        }
    }

    /**
     * The next products in id order: the catalog's, and the ones that only have a stored hash (deleted)
     *
     * @param int[] $storeIds
     * @param int $afterId
     * @return array{0: int[], 1: array<int, true>, 2: array<int, array<int, true>>} ids, the ones in the
     *         catalog, store id => the ones with a stored hash
     */
    private function group(array $storeIds, int $afterId): array
    {
        $catalog = $this->idsAfter('catalog_product_entity', 'entity_id', $afterId);
        $stored = [];
        foreach ($storeIds as $storeId) {
            $stored[$storeId] = $this->idsAfter(self::STATE_TABLE, 'product_id', $afterId, $storeId);
        }

        $productIds = array_values(array_unique(array_merge($catalog, ...array_values($stored))));
        sort($productIds);

        return [
            array_slice($productIds, 0, self::GROUP_SIZE),
            array_fill_keys($catalog, true),
            array_map(static function (array $ids): array {
                return array_fill_keys($ids, true);
            }, $stored),
        ];
    }

    /**
     * @param string $table
     * @param string $column
     * @param int $afterId
     * @param int|null $storeId
     * @return int[]
     */
    private function idsAfter(string $table, string $column, int $afterId, ?int $storeId = null): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName($table), [$column])
            ->where("$column > ?", $afterId)
            ->order("$column ASC")
            ->limit(self::GROUP_SIZE);
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }

        return array_map('intval', $connection->fetchCol($select));
    }
}
