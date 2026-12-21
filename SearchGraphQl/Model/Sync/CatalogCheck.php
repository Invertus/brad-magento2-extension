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
 * one queue some products again. What cannot be trusted or read is set aside on its own (held deletions,
 * failed ranges), and the rest of the catalog is still checked.
 */
class CatalogCheck
{
    private const STATE_TABLE = 'bradsearch_product_state';

    private const GROUP_SIZE = 1000;

    /**
     * More products gone since the last check than this share of the catalog (and than the minimum) is taken for
     * a broken read or a half-finished import, not for deletions. The same limit as BradSearch's own for
     * real-time deletions in 24 hours.
     */
    private const MAX_DELETED_SHARE = 0.01;
    private const MAX_DELETED_MINIMUM = 500;

    /**
     * Categories, options and attributes: most of them gone at once, and more than the minimum
     */
    private const MAX_NAMES_GONE_SHARE = 0.5;
    private const MAX_NAMES_GONE_MINIMUM = 100;

    private const COUNTS = [
        'checked' => 0, 'different' => 0, 'no_stored_hash' => 0, 'related' => 0, 'deleted' => 0,
        'deletions_held' => 0, 'names_held' => 0, 'failed' => 0,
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
     * @var FailedRanges
     */
    private FailedRanges $failedRanges;

    /**
     * @var CatalogCheckReport
     */
    private CatalogCheckReport $report;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var int
     */
    private int $pauseMilliseconds;

    /**
     * @var array<int, int> First id => last id of each run of groups the last walk could not check
     */
    private array $failed = [];

    /**
     * @param ResourceConnection $resource
     * @param ChangeFilter $changeFilter
     * @param CatalogCheckQueue $queue
     * @param ProductRelations $productRelations
     * @param RelatedDataReader $relatedData
     * @param RelatedFingerprints $fingerprints
     * @param FailedRanges $failedRanges
     * @param CatalogCheckReport $report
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
        FailedRanges $failedRanges,
        CatalogCheckReport $report,
        LoggerInterface $logger,
        int $pauseMilliseconds = 500
    ) {
        $this->resource = $resource;
        $this->changeFilter = $changeFilter;
        $this->queue = $queue;
        $this->productRelations = $productRelations;
        $this->relatedData = $relatedData;
        $this->fingerprints = $fingerprints;
        $this->failedRanges = $failedRanges;
        $this->report = $report;
        $this->logger = $logger;
        $this->pauseMilliseconds = $pauseMilliseconds;
    }

    /**
     * Find the products that differ, list their ids, and queue them in the store views that send
     *
     * @param int[] $storeIds Every store view to check
     * @param int[] $sendStoreIds Of them, the ones whose differences are queued
     * @param int[] $forcedStoreIds Of them, the ones to queue whole: a store-wide setting changed
     * @return array<int, array<string, int>> store id => counts, see COUNTS
     * @throws \RuntimeException When the catalog cannot be what it reads as; nothing is queued then
     */
    public function check(array $storeIds, array $sendStoreIds, array $forcedStoreIds): array
    {
        $send = array_fill_keys($sendStoreIds, true);
        $forced = array_fill_keys($forcedStoreIds, true);
        $seen = [];
        $names = [];
        $namesHeld = [];
        $retry = [];
        foreach ($storeIds as $storeId) {
            $seen[$storeId] = $this->fingerprints->isSeen($storeId);
            [$names[$storeId], $namesHeld[$storeId]] = $this->changedNames($storeId, $seen[$storeId]);
            $retry[$storeId] = isset($send[$storeId]) ? $this->failedRanges->get($storeId) : [];
        }

        $this->report->start();
        $deleted = array_fill_keys($storeIds, []);
        $counts = $this->walk($storeIds, function (
            int $storeId,
            array $result,
            array $inCatalog,
            array $rows,
            array $stored
        ) use (
            $send,
            $forced,
            $seen,
            $names,
            $retry,
            &$deleted
        ): int {
            $changed = array_values(array_intersect($result['changed'], $inCatalog));
            $gone = array_values(array_diff($result['changed'], $inCatalog));
            $deleted[$storeId] = array_merge($deleted[$storeId], $gone);
            [$changedRows, $unseenRows, $movedForParents] = $this->changedRows($storeId, $rows);
            if ($seen[$storeId]) {
                $changedRows += $unseenRows;
                $movedForParents = array_merge($movedForParents, array_keys($unseenRows));
                $unseenRows = [];
            }
            $related = [array_keys($changedRows), $this->using($names[$storeId], $inCatalog, $storeId)];
            $whole = isset($forced[$storeId]) ? $inCatalog : [];
            foreach ($retry[$storeId] as $range) {
                $ids = array_values(array_filter($inCatalog, static function (int $id) use ($range): bool {
                    return $id >= $range['from'] && $id <= $range['to'];
                }));
                $related[] = $this->using(array_map('array_flip', $range['names']), $ids, $storeId);
                $whole = $range['forced'] ? array_merge($whole, $ids) : $whole;
            }
            $related[] = $this->parentsOf(array_merge(
                array_intersect($result['moved_for_parents'], $inCatalog),
                $movedForParents
            ));
            $related = array_values(array_unique(array_merge(...$related)));
            $onlyRelated = array_values(array_diff($related, $changed));
            $this->report->add($storeId, 'different', $changed);
            $this->report->add($storeId, 'related', $onlyRelated);

            if (isset($send[$storeId])) {
                // Parents first: once a child is sent and its hash stored, nothing else tells its parent changed.
                $this->queue->add($storeId, array_values(array_unique(array_merge($whole, $related))), true);
                $this->queue->add($storeId, $changed);
                $this->fingerprints->save($storeId, RelatedFingerprints::PRODUCT, $changedRows);
                $this->cleanUp($storeId, array_diff_key($stored, array_flip($inCatalog), array_flip($gone)));
            }
            $this->fingerprints->save($storeId, RelatedFingerprints::PRODUCT, $unseenRows);

            return count($onlyRelated);
        });

        foreach ($storeIds as $storeId) {
            $counts[$storeId]['names_held'] = $namesHeld[$storeId];
            $this->handleDeleted($storeId, $deleted[$storeId], isset($send[$storeId]), $counts[$storeId]);
            if (isset($send[$storeId])) {
                // Before the names count as handled: the failed products may show one of them.
                $this->failedRanges->replace(
                    $storeId,
                    $this->failed,
                    array_map('array_keys', $names[$storeId]),
                    isset($forced[$storeId])
                );
                foreach ($names[$storeId] as $type => $hashes) {
                    $this->fingerprints->save($storeId, $type, $hashes);
                }
            }
            if (!$seen[$storeId] && $counts[$storeId]['failed'] === 0) {
                $this->fingerprints->markSeen($storeId);
            }
        }
        $this->report->finish();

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
            $this->changeFilter->store(
                $result['hashes'],
                $storeId,
                $this->changeFilter->claim($result['stored'], $result['hashes'], $storeId)
            );
            $this->fingerprints->save($storeId, RelatedFingerprints::PRODUCT, $rows);

            return 0;
        });
        foreach ($storeIds as $storeId) {
            $this->fingerprints->markSeen($storeId);
            $this->failedRanges->clear($storeId);
        }

        return $counts;
    }

    /**
     * @param int[] $storeIds
     * @param callable $handle Called per group and store view with the store id, the filter's result, the ids in
     *        the catalog, their row fingerprints and the stored hashes; returns how many related products it found
     * @return array<int, array<string, int>>
     * @throws \RuntimeException
     */
    private function walk(array $storeIds, callable $handle): array
    {
        $counts = array_fill_keys($storeIds, self::COUNTS);
        if (empty($this->catalogAfter(0))) {
            throw new \RuntimeException('The catalog reads as empty');
        }

        $this->failed = [];
        $lastId = 0;
        $failedFrom = null;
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
                    $result['stored'] = array_intersect_key($result['stored'], array_flip($own));
                    $ownStored = array_intersect_key($stored[$storeId], array_flip($productIds));
                    $related = $handle($storeId, $result, $catalogIds, $rows[$storeId], $ownStored);

                    $changed = array_flip($result['changed']);
                    $counts[$storeId]['checked'] += count($own);
                    $counts[$storeId]['different'] += count($changed);
                    $counts[$storeId]['no_stored_hash'] += count(array_diff_key($changed, $stored[$storeId]));
                    $counts[$storeId]['related'] += $related;
                    $counts[$storeId]['deleted'] += count(array_diff_key($changed, array_flip($catalogIds)));
                }
                $failedFrom = null;
            } catch (\Throwable $e) {
                foreach ($storeIds as $storeId) {
                    $counts[$storeId]['failed'] += count($productIds);
                }
                $failedFrom = $failedFrom ?? $productIds[0];
                $this->failed[$failedFrom] = $lastId;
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
     * Categories, options and attributes whose name or definition is not what was last handled. When most of a
     * type is gone at once, the gone ones are held until someone accepts them, and the rest still counts.
     *
     * @param int $storeId
     * @param bool $seen
     * @return array{0: array<string, array<int, string|null>>, 1: int} type => id => new hash, null for a deleted
     *         one; and how many are held
     */
    private function changedNames(int $storeId, bool $seen): array
    {
        $changed = [];
        $held = 0;
        foreach (RelatedDataReader::NAMES as $type) {
            $current = $this->relatedData->names($type, $storeId);
            $stored = $this->fingerprints->stored($storeId, $type);
            $goneByState = [];
            foreach (array_diff_key($stored, $current) as $id => $hash) {
                $goneByState[RelatedFingerprints::STATES[$hash] ?? 'new'][$id] = null;
            }
            $gone = ($goneByState['accepted'] ?? []) + ($goneByState['new'] ?? []);
            $new = $goneByState['new'] ?? [];
            if (count($new) > max(self::MAX_NAMES_GONE_MINIMUM, count($stored) * self::MAX_NAMES_GONE_SHARE)) {
                $this->logger->error(
                    'BradSearch Catalog check: Most entries are gone at once, held back. If they really were '
                    . 'deleted, run bradsearch:catalog-check:accept',
                    ['store_id' => $storeId, 'type' => $type, 'read' => count($current), 'known' => count($stored)]
                );
                $this->fingerprints->hold($storeId, $type, array_keys($new));
                $gone = $goneByState['accepted'] ?? [];
                $held += count($new);
            }
            $held += count($goneByState['held'] ?? []);

            if (!$seen) {
                $this->fingerprints->save($storeId, $type, array_diff_key($current, $stored));
                $stored += $current;
            }
            $changed[$type] = array_diff_assoc($current, $stored) + $gone;
        }

        return [$changed, $held];
    }

    /**
     * @param int $storeId
     * @param array<int, string> $rows product id => hash now
     * @return array{0: array<int, string>, 1: array<int, string>, 2: int[]} The ones that are not what was last
     *         handled, the ones never seen, and the ids of the first where something moved that a parent uses
     */
    private function changedRows(int $storeId, array $rows): array
    {
        if (empty($rows)) {
            return [[], [], []];
        }
        $stored = $this->fingerprints->stored($storeId, RelatedFingerprints::PRODUCT, array_keys($rows));

        $changed = array_diff_assoc(array_intersect_key($rows, $stored), $stored);

        return [
            $changed,
            array_diff_key($rows, $stored),
            array_values(array_filter(array_keys($changed), static function (int $id) use ($rows, $stored): bool {
                return RelatedDataReader::movedForParents($stored[$id], $rows[$id]);
            })),
        ];
    }

    /**
     * @param array<string, array<int, mixed>> $names type => changed entries as keys
     * @param int[] $productIds
     * @param int $storeId
     * @return int[] Of these products, the ones that show one of the entries
     */
    private function using(array $names, array $productIds, int $storeId): array
    {
        $using = [];
        foreach ($names as $type => $entries) {
            $using[] = $this->relatedData->productsUsing($type, array_keys($entries), $productIds, $storeId);
        }

        return array_merge([], ...$using);
    }

    /**
     * A bundle, grouped or configurable product's price comes from its children, and its hash holds only their
     * ids.
     *
     * @param int[] $moved Products where something moved that a parent uses
     * @return int[]
     */
    private function parentsOf(array $moved): array
    {
        return array_merge([], ...array_values(
            $this->productRelations->parentsOf(array_values(array_unique($moved)))
        ));
    }

    /**
     * Deletions are judged once: what an earlier check held or sent does not count again, so it cannot hide or
     * hold a later deletion.
     *
     * @param int $storeId
     * @param int[] $gone
     * @param bool $send
     * @param array<string, int> $count Changed when deletions are held
     * @return void
     */
    private function handleDeleted(int $storeId, array $gone, bool $send, array &$count): void
    {
        $known = $this->queue->deletions($storeId);
        if ($count['failed'] === 0) {
            $this->queue->release($storeId, array_values(array_diff(array_keys(array_filter($known)), $gone)));
        }

        $new = array_values(array_diff($gone, array_keys($known)));
        $held = array_values(array_intersect($gone, array_keys(array_filter($known))));
        if (count($new) > max(self::MAX_DELETED_MINIMUM, $count['checked'] * self::MAX_DELETED_SHARE)) {
            $this->logger->error(
                'BradSearch Catalog check: Too many products are gone at once, held back. If they really were '
                . 'deleted, run bradsearch:catalog-check:accept',
                ['store_id' => $storeId, 'product_count' => count($new)]
            );
            $this->queue->hold($storeId, $new);
            $held = array_merge($held, $new);
        } elseif ($send) {
            $this->queue->addDeleted($storeId, $new);
        }

        $this->report->add($storeId, 'deleted', array_values(array_diff($gone, $held)));
        $this->report->add($storeId, 'deletion held', $held);
        $count['different'] -= count($held);
        $count['deleted'] -= count($held);
        $count['deletions_held'] = count($held);
    }

    /**
     * Products gone from the catalog whose deletion BradSearch was told about. Created again with the same id,
     * one has no hash and is found like any new product.
     *
     * @param int $storeId
     * @param array<int, string> $stored product id => stored hash
     * @return void
     */
    private function cleanUp(int $storeId, array $stored): void
    {
        if (empty($stored)) {
            return;
        }
        $this->changeFilter->drop($stored, $storeId);
        $this->fingerprints->save(
            $storeId,
            RelatedFingerprints::PRODUCT,
            array_fill_keys(array_keys($stored), null)
        );
    }

    /**
     * The next products in id order: the catalog's, and the ones that only have a stored hash (deleted)
     *
     * @param int[] $storeIds
     * @param int $afterId
     * @return array{0: int[], 1: int[], 2: array<int, array<int, string>>} ids, ids in the catalog, store id =>
     *         product id => stored hash
     */
    private function group(array $storeIds, int $afterId): array
    {
        $catalog = $this->catalogAfter($afterId);
        $stored = [];
        foreach ($storeIds as $storeId) {
            $stored[$storeId] = $this->storedAfter($afterId, $storeId);
        }

        $productIds = array_values(array_unique(array_merge($catalog, ...array_map('array_keys', array_values($stored)))));
        sort($productIds);

        return [array_slice($productIds, 0, self::GROUP_SIZE), $catalog, $stored];
    }

    /**
     * @param int $afterId
     * @return int[]
     */
    private function catalogAfter(int $afterId): array
    {
        $connection = $this->resource->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('catalog_product_entity'), ['entity_id'])
                ->where('entity_id > ?', $afterId)
                ->order('entity_id ASC')
                ->limit(self::GROUP_SIZE)
        ));
    }

    /**
     * @param int $afterId
     * @param int $storeId
     * @return array<int, string> product id => stored hash
     */
    private function storedAfter(int $afterId, int $storeId): array
    {
        $connection = $this->resource->getConnection();

        return array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from($this->resource->getTableName(self::STATE_TABLE), ['product_id', 'hash'])
                ->where('product_id > ?', $afterId)
                ->where('store_id = ?', $storeId)
                ->order('product_id ASC')
                ->limit(self::GROUP_SIZE)
        ));
    }
}
