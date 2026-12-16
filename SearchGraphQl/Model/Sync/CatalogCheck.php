<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Compares the whole catalog with what BradSearch was last told. Finds what never reached a changelog: rows
 * written straight to the database, a missed change, a product deleted without a notification, a renamed
 * category or option, a price that changes with the date.
 *
 * Reads tables only, 1,000 products at a time with a pause in between. No product is loaded.
 *
 * A change is queued before anything records it as handled, so a run that stops half-way only makes the next
 * one queue some products again.
 */
class CatalogCheck
{
    private const STATE_TABLE = 'bradsearch_product_state';

    private const GROUP_SIZE = 1000;

    /**
     * Product ids per log line
     */
    private const LOG_IDS = 500;

    /**
     * More products gone at once than this share of the catalog (and than the minimum) is taken for a broken
     * read or a half-finished import, not for deletions.
     */
    private const MAX_DELETED_SHARE = 0.05;
    private const MAX_DELETED_MINIMUM = 100;

    private const COUNTS = [
        'checked' => 0, 'different' => 0, 'no_stored_hash' => 0, 'related' => 0, 'deleted' => 0,
        'deleted_refused' => 0, 'failed' => 0,
    ];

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
     * @var ProductRelations
     */
    private ProductRelations $productRelations;

    /**
     * @var RelatedDataReader
     */
    private RelatedDataReader $relatedData;

    /**
     * @var RelatedFingerprints
     */
    private RelatedFingerprints $fingerprints;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var int
     */
    private int $pauseMilliseconds;

    /**
     * @var array<int, array<string, int[]>> store id => reason => product ids not logged yet
     */
    private array $toLog = [];

    /**
     * @param ResourceConnection $resource
     * @param ChangeFilter $changeFilter
     * @param CatalogCheckQueue $queue
     * @param ProductRelations $productRelations
     * @param RelatedDataReader $relatedData
     * @param RelatedFingerprints $fingerprints
     * @param LoggerInterface $logger
     * @param int $pauseMilliseconds Between two groups of products
     */
    public function __construct(
        ResourceConnection $resource,
        ChangeFilter $changeFilter,
        CatalogCheckQueue $queue,
        ProductRelations $productRelations,
        RelatedDataReader $relatedData,
        RelatedFingerprints $fingerprints,
        LoggerInterface $logger,
        int $pauseMilliseconds = 500
    ) {
        $this->resource = $resource;
        $this->changeFilter = $changeFilter;
        $this->queue = $queue;
        $this->productRelations = $productRelations;
        $this->relatedData = $relatedData;
        $this->fingerprints = $fingerprints;
        $this->logger = $logger;
        $this->pauseMilliseconds = $pauseMilliseconds;
    }

    /**
     * Find the products that differ, log their ids, and queue them in the store views that send
     *
     * @param int[] $storeIds Every store view to check
     * @param int[] $sendStoreIds Of them, the ones whose differences are queued
     * @param int[] $forcedStoreIds Of them, the ones to queue whole: a store-wide setting changed
     * @return array<int, array<string, int>> store id => counts, see COUNTS
     * @throws \RuntimeException When the catalog cannot be what it reads as; nothing is queued then
     */
    public function check(array $storeIds, array $sendStoreIds, array $forcedStoreIds): array
    {
        $this->toLog = [];
        $send = array_fill_keys($sendStoreIds, true);
        $forced = array_fill_keys($forcedStoreIds, true);
        $seen = [];
        $names = [];
        foreach ($storeIds as $storeId) {
            $seen[$storeId] = $this->fingerprints->isSeen($storeId);
            $names[$storeId] = $this->changedNames($storeId, $seen[$storeId]);
        }

        $deleted = array_fill_keys($storeIds, []);
        $counts = $this->walk($storeIds, function (
            int $storeId,
            array $result,
            array $inCatalog,
            array $rows
        ) use (
            $send,
            $forced,
            $seen,
            $names,
            &$deleted
        ): int {
            $changed = array_values(array_intersect($result['changed'], $inCatalog));
            foreach (array_diff($result['changed'], $inCatalog) as $productId) {
                $deleted[$storeId][] = $productId;
            }
            [$changedRows, $unseenRows] = $this->changedRows($storeId, $rows);
            if ($seen[$storeId]) {
                $changedRows += $unseenRows;
                $unseenRows = [];
            }
            $related = $this->related($storeId, $changed, $inCatalog, $names[$storeId], $changedRows);
            $this->log($storeId, 'different', $changed);
            $this->log($storeId, 'related', array_diff($related, $changed));

            if (isset($send[$storeId])) {
                // Parents first: once a child is sent and its hash stored, nothing else tells its parent changed.
                $this->queue->add($storeId, isset($forced[$storeId]) ? $inCatalog : $related, true);
                $this->queue->add($storeId, $changed);
                $this->fingerprints->save($storeId, RelatedFingerprints::PRODUCT, $changedRows);
            }
            $this->fingerprints->save($storeId, RelatedFingerprints::PRODUCT, $unseenRows);

            return count(array_diff($related, $changed));
        });

        foreach ($storeIds as $storeId) {
            $this->handleDeleted($storeId, $deleted[$storeId], isset($send[$storeId]), $counts[$storeId]);
            if ($counts[$storeId]['failed'] === 0) {
                if (isset($send[$storeId])) {
                    foreach ($names[$storeId] as $type => $hashes) {
                        $this->fingerprints->save($storeId, $type, $hashes);
                    }
                }
                if (!$seen[$storeId]) {
                    $this->fingerprints->markSeen($storeId);
                }
            }
        }
        $this->flushLog();

        return $counts;
    }

    /**
     * Record the catalog as it is now as what BradSearch holds, and send nothing.
     *
     * Right only when a full sync starts afterwards: it reads everything this skips.
     *
     * @param int[] $storeIds
     * @return array<int, array<string, int>> store id => counts, see COUNTS
     */
    public function baseline(array $storeIds): array
    {
        foreach ($storeIds as $storeId) {
            foreach (RelatedDataReader::NAMES as $type) {
                $current = $this->relatedData->names($type, $storeId);
                $gone = array_diff_key($this->fingerprints->stored($storeId, $type), $current);
                $this->fingerprints->save($storeId, $type, $current + array_fill_keys(array_keys($gone), null));
            }
        }
        $counts = $this->walk($storeIds, function (int $storeId, array $result, array $inCatalog, array $rows): int {
            $this->changeFilter->store($result['hashes'], $storeId);
            $this->fingerprints->save($storeId, RelatedFingerprints::PRODUCT, $rows);

            return 0;
        });
        foreach ($storeIds as $storeId) {
            $this->fingerprints->markSeen($storeId);
        }

        return $counts;
    }

    /**
     * @param int[] $storeIds
     * @param callable $handle Called per group and store view with the store id, the filter's result, the ids in
     *        the catalog and their row fingerprints; returns how many related products it found
     * @return array<int, array<string, int>>
     * @throws \RuntimeException
     */
    private function walk(array $storeIds, callable $handle): array
    {
        $counts = array_fill_keys($storeIds, self::COUNTS);
        if (empty($this->idsAfter('catalog_product_entity', 'entity_id', 0))) {
            throw new \RuntimeException('The catalog reads as empty');
        }

        $lastId = 0;
        while (true) {
            [$productIds, $inCatalog, $stored] = $this->group($storeIds, $lastId);
            if (empty($productIds)) {
                return $counts;
            }
            $lastId = end($productIds);

            try {
                $results = $this->changeFilter->filter(array_fill_keys($storeIds, $productIds));
                $catalogIds = array_values(array_intersect($productIds, $inCatalog));
                $rows = $this->relatedData->productRows($catalogIds, $storeIds);
                foreach ($storeIds as $storeId) {
                    // An id only another store view has a hash for was never in this one's index.
                    $own = array_values(array_unique(array_merge(
                        $catalogIds,
                        array_intersect($productIds, array_keys($stored[$storeId]))
                    )));
                    $result = $results[$storeId];
                    $result['changed'] = array_values(array_intersect($result['changed'], $own));
                    $result['hashes'] = array_intersect_key($result['hashes'], array_flip($own));
                    $related = $handle($storeId, $result, $catalogIds, $rows[$storeId]);

                    $changed = array_flip($result['changed']);
                    $counts[$storeId]['checked'] += count($own);
                    $counts[$storeId]['different'] += count($changed);
                    $counts[$storeId]['no_stored_hash'] += count(array_diff_key($changed, $stored[$storeId]));
                    $counts[$storeId]['related'] += $related;
                    $counts[$storeId]['deleted'] += count(array_diff_key($changed, array_flip($catalogIds)));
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
     * Categories, options and attributes whose name or definition is not what was last handled
     *
     * @param int $storeId
     * @param bool $seen
     * @return array<string, array<int, string|null>> type => id => new hash, null for a deleted one
     * @throws \RuntimeException
     */
    private function changedNames(int $storeId, bool $seen): array
    {
        $changed = [];
        foreach (RelatedDataReader::NAMES as $type) {
            $current = $this->relatedData->names($type, $storeId);
            $stored = $this->fingerprints->stored($storeId, $type);
            if (count(array_diff_key($stored, $current)) > max(self::MAX_DELETED_MINIMUM, count($stored) / 2)) {
                throw new \RuntimeException(sprintf(
                    'Only %d of %d known %s entries were read for store view %d. If they really were deleted, run '
                    . 'bradsearch:catalog-check:baseline and a full sync',
                    count($current),
                    count($stored),
                    $type,
                    $storeId
                ));
            }
            if (!$seen) {
                $this->fingerprints->save($storeId, $type, array_diff_key($current, $stored));
                $stored += $current;
            }
            $changed[$type] = array_diff_assoc($current, $stored)
                + array_fill_keys(array_keys(array_diff_key($stored, $current)), null);
        }

        return $changed;
    }

    /**
     * @param int $storeId
     * @param array<int, string> $rows product id => hash now
     * @return array{0: array<int, string>, 1: array<int, string>} The ones that are not what was last handled, and
     *         the ones never seen
     */
    private function changedRows(int $storeId, array $rows): array
    {
        if (empty($rows)) {
            return [[], []];
        }
        $stored = $this->fingerprints->stored($storeId, RelatedFingerprints::PRODUCT, array_keys($rows));

        return [array_diff_assoc(array_intersect_key($rows, $stored), $stored), array_diff_key($rows, $stored)];
    }

    /**
     * Products that must be sent although their own hash may be the same
     *
     * @param int $storeId
     * @param int[] $changed
     * @param int[] $inCatalog
     * @param array<string, array<int, string|null>> $names From changedNames()
     * @param array<int, string> $changedRows From changedRows()
     * @return int[]
     */
    private function related(int $storeId, array $changed, array $inCatalog, array $names, array $changedRows): array
    {
        $related = [array_keys($changedRows)];
        foreach ($names as $type => $hashes) {
            $related[] = $this->relatedData->productsUsing($type, array_keys($hashes), $inCatalog, $storeId);
        }
        // A bundle, grouped or configurable product's price comes from its children, and its hash holds only
        // their ids.
        $sources = array_values(array_unique(array_merge($changed, ...$related)));
        foreach ($this->productRelations->parentsOf($sources) as $parentIds) {
            $related[] = $parentIds;
        }

        return array_values(array_unique(array_merge([], ...$related)));
    }

    /**
     * @param int $storeId
     * @param int[] $deleted
     * @param bool $send
     * @param array<string, int> $count Changed when the deletions are refused
     * @return void
     */
    private function handleDeleted(int $storeId, array $deleted, bool $send, array &$count): void
    {
        if (count($deleted) > max(self::MAX_DELETED_MINIMUM, $count['checked'] * self::MAX_DELETED_SHARE)) {
            $this->logger->error(
                'BradSearch Catalog check: Too many products are gone at once, not treated as deleted. If they '
                . 'really were deleted, run bradsearch:catalog-check:baseline and a full sync',
                ['store_id' => $storeId, 'product_count' => count($deleted)]
            );
            $count['different'] -= count($deleted);
            $count['deleted'] = 0;
            $count['deleted_refused'] = count($deleted);
            return;
        }

        $this->log($storeId, 'deleted', $deleted);
        if ($send) {
            $this->queue->add($storeId, $deleted);
        }
    }

    /**
     * @param int $storeId
     * @param string $reason
     * @param int[] $productIds
     * @return void
     */
    private function log(int $storeId, string $reason, array $productIds): void
    {
        $this->toLog[$storeId][$reason] = array_merge($this->toLog[$storeId][$reason] ?? [], array_values($productIds));
        if (count($this->toLog[$storeId][$reason]) >= self::LOG_IDS) {
            $this->flushLog();
        }
    }

    /**
     * Every id, so the result can be compared with what a full sync finds
     *
     * @return void
     */
    private function flushLog(): void
    {
        foreach ($this->toLog as $storeId => $reasons) {
            foreach ($reasons as $reason => $productIds) {
                foreach (array_chunk($productIds, self::LOG_IDS) as $ids) {
                    $this->logger->info('BradSearch Catalog check: Products to send', [
                        'store_id' => $storeId,
                        'reason' => $reason,
                        'product_ids' => implode(',', $ids)
                    ]);
                }
            }
        }
        $this->toLog = [];
    }

    /**
     * The next products in id order: the catalog's, and the ones that only have a stored hash (deleted)
     *
     * @param int[] $storeIds
     * @param int $afterId
     * @return array{0: int[], 1: int[], 2: array<int, array<int, int>>} ids, ids in the catalog, store id => ids
     *         with a stored hash as keys
     */
    private function group(array $storeIds, int $afterId): array
    {
        $catalog = $this->idsAfter('catalog_product_entity', 'entity_id', $afterId);
        $stored = [];
        foreach ($storeIds as $storeId) {
            $stored[$storeId] = array_flip($this->idsAfter(self::STATE_TABLE, 'product_id', $afterId, $storeId));
        }

        $productIds = array_values(array_unique(array_merge($catalog, ...array_map('array_keys', array_values($stored)))));
        sort($productIds);

        return [array_slice($productIds, 0, self::GROUP_SIZE), $catalog, $stored];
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
