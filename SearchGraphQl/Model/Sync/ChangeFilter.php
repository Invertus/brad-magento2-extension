<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use BradSearch\SearchGraphQl\Api\ProductHashAttributeProviderInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Keeps only the products whose indexed data changed since BradSearch was last told about them.
 *
 * The changelog says a product row was written, not that anything BradSearch indexes moved:
 * bulk jobs rewrite whole catalogs every few hours. Each product gets a hash per store view of
 * what BradSearch indexes; it is sent only when that hash differs from the one stored after the
 * last successful notification.
 */
class ChangeFilter
{
    private const STATE_TABLE = 'bradsearch_product_state';

    private const BATCH_SIZE = 1000;

    /**
     * A stored value has three parts: the start of the product's hash, the start of the hash of what its parents
     * take from it, and a part that is new at every write, so a write can tell that another run wrote in between
     * even when the hashes are the same again. Values stored before the parts existed are the whole first hash: they
     * still compare equal, and once such a product changes its parents count as changed too.
     */
    private const HASH_LENGTH = 32;
    private const PARENTS_HASH_LENGTH = 16;

    /**
     * What a price is made of and whether the product is for sale, besides what the attribute providers name
     */
    private const PRICE_ATTRIBUTES = ['price', 'special_price', 'tax_class_id', 'status'];

    /**
     * To raise with any change to what every product's hash is made of
     */
    private const HASH_VERSION = '1';

    /**
     * Stored instead of a hash: equal to no hash, so the product's next check finds it changed.
     */
    private const SENDING = 'sending:';
    private const CLAIM_LENGTH = 40;
    private const CLAIMED_LENGTH = 24;
    private const UNKNOWN = 'unknown:';

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @var ProductStateReader
     */
    private ProductStateReader $reader;

    /**
     * @var ProductStateHasher
     */
    private ProductStateHasher $hasher;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var TimezoneInterface
     */
    private TimezoneInterface $timezone;

    /**
     * @var string[]
     */
    private array $attributeCodes;

    /**
     * @var ProductHashAttributeProviderInterface[]
     */
    private array $attributeProviders;

    /**
     * @var string[]
     */
    private array $providerNames;

    /**
     * @param ResourceConnection $resource
     * @param ProductStateReader $reader
     * @param ProductStateHasher $hasher
     * @param StoreManagerInterface $storeManager
     * @param TimezoneInterface $timezone
     * @param string[] $attributeCodes Attributes the sync reads whatever their search flags
     * @param ProductHashAttributeProviderInterface[] $attributeProviders
     * @throws \InvalidArgumentException
     */
    public function __construct(
        ResourceConnection $resource,
        ProductStateReader $reader,
        ProductStateHasher $hasher,
        StoreManagerInterface $storeManager,
        TimezoneInterface $timezone,
        array $attributeCodes = [],
        array $attributeProviders = []
    ) {
        foreach ($attributeProviders as $name => $provider) {
            if (!$provider instanceof ProductHashAttributeProviderInterface) {
                throw new \InvalidArgumentException(sprintf(
                    'Attribute provider "%s" must implement %s',
                    $name,
                    ProductHashAttributeProviderInterface::class
                ));
            }
        }

        $this->resource = $resource;
        $this->reader = $reader;
        $this->hasher = $hasher;
        $this->storeManager = $storeManager;
        $this->timezone = $timezone;
        $this->attributeCodes = array_values($attributeCodes);
        $this->attributeProviders = array_values($attributeProviders);
        $this->providerNames = array_map('strval', array_keys($attributeProviders));
        sort($this->providerNames);
    }

    /**
     * @return string Changes when every product's hash does: the providers' names, not what they answer
     */
    public function hashVersion(): string
    {
        return (string)hash('sha256', self::HASH_VERSION . implode('|', $this->providerNames));
    }

    /**
     * Find the products whose hash moved, for several store views in one pass over the catalog.
     *
     * @param array<int, int[]> $productIdsByStore store id => changelog product ids
     * @param array<int, int[]> $forcedByStore store id => product ids to count as changed whatever their hash
     * @return array<int, array{changed: int[], moved: int[], moved_for_parents: int[], hashes: array<int, string>, stored: array<int, string|null>}>
     *         store id => changed ids, the ones of them whose hash is not the stored one, the ones of those where
     *         something moved that a parent's price or stock comes from, their new hashes to pass to store() once
     *         BradSearch has accepted them, and the values read, to pass to claim()
     */
    public function filter(array $productIdsByStore, array $forcedByStore = []): array
    {
        $forced = [];
        foreach ($forcedByStore as $storeId => $productIds) {
            $forced[(int)$storeId] = array_flip(array_map('intval', $productIds));
        }

        $storeIds = array_map('intval', array_keys($productIdsByStore));
        $contexts = [];
        $ruleDates = [];
        foreach ($storeIds as $storeId) {
            $websiteId = (int)$this->storeManager->getStore($storeId)->getWebsiteId();
            $date = $this->timezone->scopeDate($storeId)->format('Y-m-d');
            $contexts[$storeId] = [$websiteId, $date];
            $ruleDates[$websiteId][] = $date;
        }
        $ruleDates = array_map(static function (array $dates): array {
            return array_values(array_unique($dates));
        }, $ruleDates);

        // Per store view: one view's hash must not depend on which others are hashed with it.
        $providerCodes = array_map([$this, 'providerCodes'], array_combine($storeIds, $storeIds));
        $allCodes = array_values(array_unique(array_merge([], ...array_values($providerCodes))));
        $attributeIds = $this->reader->getAttributeIdsByType(
            array_values(array_unique(array_merge($this->attributeCodes, $allCodes)))
        );
        $ownIds = [];
        $defaultScopeIds = [];
        $read = [];
        foreach ($providerCodes as $storeId => $codes) {
            $key = implode('|', $codes);
            // A price calculator may read these from the default-scope product or from the website's default store
            // view, so a change there counts even when the store view has its own value.
            $read[$key] = $read[$key] ?? [
                array_diff($allCodes, $codes) === [] ? null : $this->attributeIdsWith($codes),
                empty($codes) ? [] : $this->reader->getAttributeIds($codes),
            ];
            [$ownIds[$storeId], $defaultScopeIds[$storeId]] = $read[$key];
        }
        $defaultViews = $this->defaultViews(array_keys(array_filter($defaultScopeIds)));
        $priceIds = null;

        $wanted = [];
        $allIds = [];
        $result = [];
        foreach ($productIdsByStore as $storeId => $productIds) {
            $productIds = array_map('intval', $productIds);
            $wanted[(int)$storeId] = array_flip($productIds);
            $allIds[] = $productIds;
            $result[(int)$storeId] = [
                'changed' => [],
                'moved' => [],
                'moved_for_parents' => [],
                'hashes' => [],
                'stored' => [],
            ];
        }
        $allIds = array_values(array_unique(array_merge([], ...$allIds)));

        foreach (array_chunk($allIds, self::BATCH_SIZE) as $batch) {
            $state = $this->reader->read(
                $batch,
                array_values(array_unique(array_merge([0], $storeIds, array_values($defaultViews)))),
                $attributeIds,
                $ruleDates
            );
            $state['specialActive'] = $this->specialPricesActive($state['specialDates'] ?? [], $storeIds);
            $stored = $this->loadStored($batch, $storeIds);

            foreach ($storeIds as $storeId) {
                [$websiteId, $date] = $contexts[$storeId];
                foreach ($batch as $productId) {
                    if (!isset($wanted[$storeId][$productId])) {
                        continue;
                    }

                    $hash = $this->hasher->hash(
                        $state,
                        $productId,
                        $storeId,
                        $websiteId,
                        $date,
                        $defaultScopeIds[$storeId],
                        $defaultViews[$storeId] ?? 0,
                        $ownIds[$storeId]
                    );
                    $value = $stored[$storeId][$productId] ?? null;
                    $moved = $value === null || strncmp($value, $hash, self::HASH_LENGTH) !== 0;
                    if (!$moved && !isset($forced[$storeId][$productId])) {
                        continue;
                    }

                    $priceIds = $priceIds ?? $this->reader->getAttributeIds(self::PRICE_ATTRIBUTES);
                    $forParents = (string)substr($this->hasher->hashForParents(
                        $state,
                        $productId,
                        $storeId,
                        $websiteId,
                        $date,
                        array_flip(array_merge($priceIds, $defaultScopeIds[$storeId])),
                        $defaultScopeIds[$storeId],
                        $defaultViews[$storeId] ?? 0
                    ), 0, self::PARENTS_HASH_LENGTH);
                    $result[$storeId]['changed'][] = $productId;
                    $result[$storeId]['hashes'][$productId] = substr($hash, 0, self::HASH_LENGTH) . $forParents;
                    $result[$storeId]['stored'][$productId] = $value;
                    if ($moved
                        && (string)substr((string)$value, self::HASH_LENGTH, self::PARENTS_HASH_LENGTH) !== $forParents
                    ) {
                        $result[$storeId]['moved_for_parents'][] = $productId;
                    }
                    if ($moved) {
                        $result[$storeId]['moved'][] = $productId;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Take these products for one push, before it is sent. Until store() their next check finds them changed,
     * so a push that is cut off, times out or is never stored is sent again.
     *
     * A product another run has claimed or stored since filter() read it gets an unknown state instead: of two
     * pushes at once nothing tells which state BradSearch read last. Neither run stores a hash then, and the
     * product's next check sends it once more.
     *
     * @param array<int, string|null> $stored product id => the value filter() read
     * @param array<int, string> $hashes product id => hash, from filter()
     * @param int $storeId
     * @return string To pass to store()
     */
    public function claim(array $stored, array $hashes, int $storeId): string
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::STATE_TABLE);
        $claim = self::SENDING . bin2hex(random_bytes(16));

        foreach (array_chunk($stored, self::BATCH_SIZE, true) as $batch) {
            $rows = [];
            foreach ($batch as $productId => $value) {
                $rows[] = [
                    'store_id' => $storeId,
                    'product_id' => (int)$productId,
                    'hash' => $claim . $this->claimed($hashes[$productId]),
                ];
            }
            $connection->insertOnDuplicate($table, $rows, ['hash' => new Expression(sprintf(
                'IF(hash = %s, VALUES(hash), %s)',
                $this->valueOf($batch),
                $connection->quote($this->unknown())
            ))]);
        }

        return $claim;
    }

    /**
     * Record the hashes BradSearch has now been told about, for the products still claimed by this push.
     *
     * @param array<int, string> $hashes product id => hash, from filter()
     * @param int $storeId
     * @param string $claim From claim()
     * @return void
     */
    public function store(array $hashes, int $storeId, string $claim): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::STATE_TABLE);
        $stamp = bin2hex(random_bytes(8));

        foreach (array_chunk($hashes, self::BATCH_SIZE, true) as $batch) {
            $values = array_map(static function (string $hash) use ($stamp): string {
                return $hash . $stamp;
            }, $batch);
            $connection->update(
                $table,
                ['hash' => new Expression(sprintf(
                    'IF(LEFT(hash, %d) = %s, %s, %s)',
                    self::CLAIM_LENGTH,
                    $connection->quote($claim),
                    $this->valueOf($values),
                    $connection->quote($this->unknown())
                ))],
                ['store_id = ?' => $storeId, 'product_id IN (?)' => array_keys($batch)]
            );
        }
    }

    /**
     * Drop the hashes of products that are no longer in the catalog and whose deletion was sent. One created
     * again with the same id has no hash then, so it is sent.
     *
     * @param array<int, string> $stored product id => the value read; a newer one stays
     * @param int $storeId
     * @return void
     */
    public function drop(array $stored, int $storeId): void
    {
        $connection = $this->resource->getConnection();
        foreach (array_chunk($stored, self::BATCH_SIZE, true) as $batch) {
            $connection->delete($this->resource->getTableName(self::STATE_TABLE), [
                'store_id = ?' => $storeId,
                'product_id IN (?)' => array_keys($batch),
                'hash IN (?)' => array_values($batch),
            ]);
        }
    }

    /**
     * Forget what BradSearch was told about these products, so their next change is sent whatever its hash. A
     * push that has claimed them stores nothing for them.
     * For products sent without the filter: BradSearch may now hold something other than the stored hash.
     *
     * @param int[] $productIds
     * @param int $storeId
     * @return void
     */
    public function forget(array $productIds, int $storeId): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::STATE_TABLE);
        // No table, no stored hashes: the filter fails and everything is sent anyway.
        if (!$connection->isTableExists($table)) {
            return;
        }

        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        foreach (array_chunk($productIds, self::BATCH_SIZE) as $batch) {
            $connection->update(
                $table,
                ['hash' => $this->unknown()],
                ['store_id = ?' => $storeId, 'product_id IN (?)' => $batch]
            );
        }
    }

    /**
     * Called while BradSearch reads these products. One whose data is not what its hash says may have been read in
     * between two changes: changed back before the next check, its hash is the stored one again and BradSearch keeps
     * what it read. With an unknown state it is sent once more.
     *
     * @param int[] $productIds
     * @param int $storeId
     * @return void
     */
    public function forgetIfOther(array $productIds, int $storeId): void
    {
        $filtered = $this->filter([$storeId => $productIds])[$storeId];
        $other = [];
        foreach ($filtered['moved'] as $productId) {
            $value = $filtered['stored'][$productId];
            if ($value === null || strpos($value, self::UNKNOWN) === 0
                || (strpos($value, self::SENDING) === 0
                    && substr($value, self::CLAIM_LENGTH) === $this->claimed($filtered['hashes'][$productId]))
            ) {
                continue;
            }
            $other[$productId] = $value;
        }

        foreach (array_chunk($other, self::BATCH_SIZE, true) as $batch) {
            $this->resource->getConnection()->update(
                $this->resource->getTableName(self::STATE_TABLE),
                ['hash' => $this->unknown()],
                [
                    'store_id = ?' => $storeId,
                    'product_id IN (?)' => array_keys($batch),
                    'hash IN (?)' => array_values($batch),
                ]
            );
        }
    }

    /**
     * @param string $hash
     * @return string What a claim keeps of the hash it was made for
     */
    private function claimed(string $hash): string
    {
        return (string)substr($hash, 0, self::CLAIMED_LENGTH);
    }

    /**
     * @param array<int, string|null> $values product id => value
     * @return string SQL for the row's own value, NULL for a product without one
     */
    private function valueOf(array $values): string
    {
        $connection = $this->resource->getConnection();
        $sql = '';
        foreach ($values as $productId => $value) {
            if ($value !== null) {
                $sql .= ' WHEN ' . (int)$productId . ' THEN ' . $connection->quote($value);
            }
        }

        return $sql === '' ? 'NULL' : "CASE product_id$sql END";
    }

    /**
     * @return string
     */
    private function unknown(): string
    {
        return self::UNKNOWN . bin2hex(random_bytes(16));
    }

    /**
     * @param int[] $storeIds
     * @return array<int, int> store id => its website's default store view, when that is another one
     */
    private function defaultViews(array $storeIds): array
    {
        $views = [];
        foreach ($storeIds as $storeId) {
            /** @var Store $store */
            $store = $this->storeManager->getStore($storeId);
            $website = $store->getWebsite();
            $default = $website ? $website->getDefaultStore() : null;
            if ($default && (int)$default->getId() !== $storeId) {
                $views[$storeId] = (int)$default->getId();
            }
        }

        return $views;
    }

    /**
     * Whether each product's special price applies now, the way Magento's special price decides it: the
     * store view's own dates or the default ones, against today in the admin scope.
     *
     * @param array<int, array<string, array<int, string|null>>> $dates From the reader
     * @param int[] $storeIds
     * @return array<int, array<int, bool>> product id => store id => applies now
     */
    private function specialPricesActive(array $dates, array $storeIds): array
    {
        $active = [];
        foreach ($dates as $productId => $parts) {
            foreach ($storeIds as $storeId) {
                $from = $this->storeValue($parts['from'] ?? [], $storeId);
                $to = $this->storeValue($parts['to'] ?? [], $storeId);
                if ($from === null && $to === null) {
                    continue;
                }
                $active[$productId][$storeId] = $this->timezone->isScopeDateInInterval(Store::ADMIN_CODE, $from, $to);
            }
        }

        return $active;
    }

    /**
     * @param array<int, string|null> $values store id => value
     * @param int $storeId
     * @return string|null The store view's value, even an empty one, else the default
     */
    private function storeValue(array $values, int $storeId): ?string
    {
        return array_key_exists($storeId, $values) ? $values[$storeId] : ($values[0] ?? null);
    }

    /**
     * @param int $storeId
     * @return string[]
     */
    private function providerCodes(int $storeId): array
    {
        $codes = [];
        foreach ($this->attributeProviders as $provider) {
            $codes[] = $provider->getAttributeCodes($storeId);
        }

        return array_values(array_unique(array_merge([], ...$codes)));
    }

    /**
     * @param string[] $codes One store view's provider codes
     * @return array<int, mixed> As keys, the ids of the attributes its hash is made of
     */
    private function attributeIdsWith(array $codes): array
    {
        return array_flip(array_merge([], ...array_values($this->reader->getAttributeIdsByType(
            array_values(array_unique(array_merge($this->attributeCodes, $codes)))
        ))));
    }

    /**
     * @param int[] $productIds
     * @param int[] $storeIds
     * @return array<int, array<int, string>> store id => product id => hash
     */
    private function loadStored(array $productIds, array $storeIds): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::STATE_TABLE);

        $stored = [];
        // One query per store: with both columns as IN lists MariaDB scanned the whole table.
        foreach ($storeIds as $storeId) {
            $select = $connection->select()
                ->from($table, ['store_id', 'product_id', 'hash'])
                ->where('store_id = ?', $storeId)
                ->where('product_id IN (?)', $productIds);

            foreach ($connection->fetchAll($select) as $row) {
                $stored[(int)$row['store_id']][(int)$row['product_id']] = (string)$row['hash'];
            }
        }

        return $stored;
    }
}
