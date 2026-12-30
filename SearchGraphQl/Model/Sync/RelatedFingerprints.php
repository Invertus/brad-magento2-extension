<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\FlagManager;

/**
 * What the catalog check last handled of the data RelatedDataReader reads, per store view.
 *
 * Until a store view has had one complete check its missing fingerprints are only stored: there is nothing to
 * compare them with. After that a missing one counts as changed, because it can belong to a category or an
 * option that was created, sent and then renamed since the last check.
 */
class RelatedFingerprints
{
    public const PRODUCT = 'product';

    private const TABLE = 'bradsearch_related_fingerprint';

    private const FLAG_PREFIX = 'bradsearch_related_seen_';

    private const BATCH_SIZE = 1000;

    /**
     * Stored instead of a hash for an entry that is gone: held back until someone accepts it, or accepted.
     */
    private const HELD = 'held';
    private const ACCEPTED = 'accepted';
    public const STATES = [self::HELD => 'held', self::ACCEPTED => 'accepted'];

    /**
     * Stored instead of a product's hash: BradSearch read the product while something it shows was not what the last
     * check handled. Equal to no hash, so the next check sends the product.
     */
    public const READ = 'read';

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @var FlagManager
     */
    private FlagManager $flagManager;

    /**
     * @param ResourceConnection $resource
     * @param FlagManager $flagManager
     */
    public function __construct(ResourceConnection $resource, FlagManager $flagManager)
    {
        $this->resource = $resource;
        $this->flagManager = $flagManager;
    }

    /**
     * @param int $storeId
     * @return bool Whether this store view has had a complete check
     */
    public function isSeen(int $storeId): bool
    {
        return (bool)$this->flagManager->getFlagData(self::FLAG_PREFIX . $storeId);
    }

    /**
     * @param int $storeId
     * @return void
     */
    public function markSeen(int $storeId): void
    {
        $this->flagManager->saveFlag(self::FLAG_PREFIX . $storeId, true);
    }

    /**
     * @param int $storeId
     * @param string $type
     * @param int[]|null $ids Null for all of the type
     * @return array<int, string> id => hash
     */
    public function stored(int $storeId, string $type, ?array $ids = null): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->table(), ['entity_id', 'hash'])
            ->where('store_id = ?', $storeId)
            ->where('type = ?', $type);
        if ($ids !== null) {
            $select->where('entity_id IN (?)', $ids);
        }

        return array_map('strval', $connection->fetchPairs($select));
    }

    /**
     * @param int $storeId
     * @param string $type
     * @param array<int, string|null> $hashes id => hash, null for one that no longer exists
     * @return void
     */
    public function save(int $storeId, string $type, array $hashes): void
    {
        $connection = $this->resource->getConnection();
        foreach (array_chunk($hashes, self::BATCH_SIZE, true) as $batch) {
            $rows = [];
            $gone = [];
            foreach ($batch as $id => $hash) {
                if ($hash === null) {
                    $gone[] = $id;
                } else {
                    $rows[] = ['store_id' => $storeId, 'type' => $type, 'entity_id' => $id, 'hash' => $hash];
                }
            }
            if (!empty($rows)) {
                $connection->insertOnDuplicate($this->table(), $rows, ['hash']);
            }
            if (!empty($gone)) {
                $connection->delete(
                    $this->table(),
                    ['store_id = ?' => $storeId, 'type = ?' => $type, 'entity_id IN (?)' => $gone]
                );
            }
        }
    }

    /**
     * @param int $storeId
     * @param int[] $productIds
     * @return void
     */
    public function markRead(int $storeId, array $productIds): void
    {
        $this->save($storeId, self::PRODUCT, array_fill_keys($productIds, self::READ));
    }

    /**
     * @param int $storeId
     * @param string $type
     * @param int[] $ids
     * @return void
     */
    public function hold(int $storeId, string $type, array $ids): void
    {
        $this->save($storeId, $type, array_fill_keys($ids, self::HELD));
    }

    /**
     * @return array{count: int, stores: array<int, int>} How many entries are held, each counted once though several store
     *         views hold it, and store id => how many it holds
     */
    public function held(): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table(), [])->where('hash = ?', self::HELD);

        return [
            'count' => (int)$connection->fetchOne(
                (clone $select)->columns(['count' => new Expression('COUNT(DISTINCT type, entity_id)')])
            ),
            'stores' => array_map('intval', $connection->fetchPairs(
                $select->columns(['store_id', 'count' => new Expression('COUNT(*)')])->group('store_id')
            )),
        ];
    }

    /**
     * Let the next check treat the held entries as deleted
     *
     * @return void
     */
    public function accept(): void
    {
        $this->resource->getConnection()->update(
            $this->table(),
            ['hash' => self::ACCEPTED],
            ['hash = ?' => self::HELD]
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
