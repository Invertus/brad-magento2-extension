<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

/**
 * Reads what bradProducts returns from outside the product's own rows, and finds the products that use it.
 *
 * The product hash holds category and option ids, not their names, so a rename changes no hash. These values
 * are fingerprinted on their own (RelatedFingerprints) rather than added to the product hash, which would
 * make every stored hash differ.
 */
class RelatedDataReader
{
    public const CATEGORY = 'category';
    public const OPTION = 'option';
    public const ATTRIBUTE = 'attribute';
    public const NAMES = [self::CATEGORY, self::OPTION, self::ATTRIBUTE];

    private const CATEGORY_ATTRIBUTES = ['name' => 'varchar', 'url_path' => 'varchar', 'is_active' => 'int'];

    /**
     * Tables behind a price or a URL that the product hash does not read: table => [product column, columns].
     */
    private const PRODUCT_TABLES = [
        'catalog_product_entity_tier_price' => [
            'entity_id',
            ['website_id', 'all_groups', 'customer_group_id', 'qty', 'value', 'percentage_value'],
        ],
        'catalog_product_bundle_option' => ['parent_id', ['option_id', 'required', 'type']],
        'catalog_product_bundle_selection_price' => [
            'parent_product_id',
            ['selection_id', 'website_id', 'selection_price_type', 'selection_price_value'],
        ],
        'weee_tax' => ['entity_id', ['website_id', 'country', 'state', 'attribute_id', 'value']],
    ];

    /**
     * A product's fingerprint is one part for its URLs and one for the rows a price is made of, equally long
     */
    private const URLS_LENGTH = 16;

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @var TableMaintainer
     */
    private TableMaintainer $categoryIndexTables;

    /**
     * @var array<string, int>
     */
    private array $categoryAttributeIds = [];

    /**
     * @var array<string, bool>
     */
    private array $tableExists = [];

    /**
     * @var array<int, int>
     */
    private array $rootCategories = [];

    /**
     * @param ResourceConnection $resource
     * @param TableMaintainer $categoryIndexTables
     */
    public function __construct(ResourceConnection $resource, TableMaintainer $categoryIndexTables)
    {
        $this->resource = $resource;
        $this->categoryIndexTables = $categoryIndexTables;
    }

    /**
     * Fingerprints of every category, option or attribute as one store view shows it
     *
     * @param string $type One of NAMES
     * @param int $storeId
     * @param int[]|null $ids Null for all
     * @return array<int, string> id => hash
     */
    public function names(string $type, int $storeId, ?array $ids = null): array
    {
        if ($type === self::CATEGORY) {
            return $this->categories($storeId, $ids);
        }

        return $type === self::OPTION ? $this->options($storeId, $ids) : $this->attributes($storeId);
    }

    /**
     * The categories or options these products show
     *
     * @param string $type One of NAMES
     * @param int[] $productIds
     * @param int $storeId
     * @return int[]|null Null for attributes: there are few enough to compare all of them
     */
    public function shownBy(string $type, array $productIds, int $storeId): ?array
    {
        if ($type === self::ATTRIBUTE) {
            return null;
        }
        if (empty($productIds)) {
            return [];
        }
        if ($type === self::OPTION) {
            $shown = [];
            foreach ($this->optionsOf($productIds) as $optionIds) {
                $shown += $optionIds;
            }

            return array_keys($shown);
        }

        $connection = $this->connection();
        $table = $this->categoryIndexTables->getMainTable($storeId);
        if (!$connection->isTableExists($table)) {
            return [];
        }

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($table, ['category_id'])
                ->where('product_id IN (?)', $productIds)
                ->where('category_id != ?', $this->rootCategory($storeId))
        ));
    }

    /**
     * The given products that show one of these categories, options or attributes
     *
     * @param string $type One of NAMES
     * @param int[] $ids
     * @param int[] $productIds
     * @param int $storeId
     * @return int[]
     */
    public function productsUsing(string $type, array $ids, array $productIds, int $storeId): array
    {
        if (empty($ids) || empty($productIds)) {
            return [];
        }
        if ($type === self::CATEGORY) {
            $connection = $this->connection();
            $table = $this->categoryIndexTables->getMainTable($storeId);
            if (!$connection->isTableExists($table)) {
                return [];
            }

            return array_map('intval', $connection->fetchCol(
                $connection->select()
                    ->distinct()
                    ->from($table, ['product_id'])
                    ->where('product_id IN (?)', $productIds)
                    ->where('category_id IN (?)', $ids)
                    ->where('category_id != ?', $this->rootCategory($storeId))
            ));
        }

        return $type === self::OPTION
            ? $this->productsWithOptions($ids, $productIds)
            : $this->productsWithAttributes($ids, $productIds);
    }

    /**
     * Fingerprints of each product's own rows the product hash does not read: URL rewrites, tier prices, bundle
     * options and fixed product taxes
     *
     * @param int[] $productIds
     * @param int[] $storeIds
     * @return array<int, array<int, string>> store id => product id => hash
     */
    public function productRows(array $productIds, array $storeIds): array
    {
        if (empty($productIds)) {
            return array_fill_keys($storeIds, []);
        }

        $shared = [];
        foreach (self::PRODUCT_TABLES as $table => [$productColumn, $columns]) {
            foreach ($this->rows($table, $productColumn, $columns, $productIds) as $productId => $rows) {
                $shared[$productId][$table] = $rows;
            }
        }

        $hashes = [];
        foreach ($storeIds as $storeId) {
            $urls = $this->rows('url_rewrite', 'entity_id', ['request_path'], $productIds, [
                'entity_type = ?' => 'product',
                'store_id = ?' => $storeId,
                'redirect_type = ?' => 0,
            ]);
            foreach ($productIds as $productId) {
                $hashes[$storeId][$productId] = substr($this->rowsHash($urls[$productId] ?? []), 0, self::URLS_LENGTH)
                    . substr($this->rowsHash($shared[$productId] ?? []), 0, self::URLS_LENGTH);
            }
        }

        return $hashes;
    }

    /**
     * @param string $stored From productRows() at an earlier time
     * @param string $now From productRows()
     * @return bool Whether something moved that a parent's price comes from; its children's URLs do not reach it
     */
    public static function movedForParents(string $stored, string $now): bool
    {
        return (string)substr($stored, self::URLS_LENGTH) !== (string)substr($now, self::URLS_LENGTH);
    }

    /**
     * @param string $table
     * @param string $productColumn
     * @param string[] $columns
     * @param int[] $productIds
     * @param array<string, mixed> $where
     * @return array<int, string[]> product id => its rows, sorted
     */
    private function rows(string $table, string $productColumn, array $columns, array $productIds, array $where = []): array
    {
        $connection = $this->connection();
        $this->tableExists[$table] = $this->tableExists[$table] ?? $connection->isTableExists($this->table($table));
        if (!$this->tableExists[$table]) {
            return [];
        }

        $select = $connection->select()
            ->from($this->table($table), array_merge(['owner' => $productColumn], $columns))
            ->where($productColumn . ' IN (?)', $productIds);
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }

        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $productId = (int)$row['owner'];
            unset($row['owner']);
            $rows[$productId][] = implode('|', $row);
        }

        return array_map(static function (array $lines): array {
            sort($lines, SORT_STRING);
            return $lines;
        }, $rows);
    }

    /**
     * @param array<int|string, mixed> $rows
     * @return string
     * @throws \JsonException
     */
    private function rowsHash(array $rows): string
    {
        return (string)hash('md5', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * @param int $storeId
     * @param int[]|null $ids
     * @return array<int, string>
     */
    private function categories(int $storeId, ?array $ids): array
    {
        $connection = $this->connection();
        $select = $connection->select()->from(['e' => $this->table('catalog_category_entity')], ['entity_id']);
        if ($ids !== null) {
            $select->where('e.entity_id IN (?)', $ids);
        }
        $parts = ['e.path', 'e.level'];
        foreach (self::CATEGORY_ATTRIBUTES as $code => $backendType) {
            $this->categoryAttributeIds[$code] = $this->categoryAttributeIds[$code] ?? (int)$connection->fetchOne(
                $connection->select()
                    ->from(['a' => $this->table('eav_attribute')], ['attribute_id'])
                    ->joinInner(['t' => $this->table('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
                    ->where('t.entity_type_code = ?', 'catalog_category')
                    ->where('a.attribute_code = ?', $code)
            );
            $attributeId = $this->categoryAttributeIds[$code];
            foreach (['d' => 0, 's' => $storeId] as $alias => $scope) {
                $select->joinLeft(
                    ["{$alias}_$code" => $this->table('catalog_category_entity_' . $backendType)],
                    "{$alias}_$code.entity_id = e.entity_id AND {$alias}_$code.attribute_id = $attributeId"
                    . " AND {$alias}_$code.store_id = $scope",
                    []
                );
            }
            $parts[] = "IFNULL(IF(s_$code.value_id IS NOT NULL, s_$code.value, d_$code.value), '')";
        }

        return $this->hashes($select->columns(['hash' => $this->md5($parts)]));
    }

    /**
     * @param int $storeId
     * @param int[]|null $ids
     * @return array<int, string>
     */
    private function options(int $storeId, ?array $ids): array
    {
        $values = $this->table('eav_attribute_option_value');
        $select = $this->connection()->select()
            ->from(['o' => $this->table('eav_attribute_option')], ['option_id'])
            ->joinInner(['a' => $this->table('eav_attribute')], 'a.attribute_id = o.attribute_id', [])
            ->joinInner(['t' => $this->table('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
            ->joinLeft(['d' => $values], 'd.option_id = o.option_id AND d.store_id = 0', [])
            ->joinLeft(['s' => $values], 's.option_id = o.option_id AND s.store_id = ' . $storeId, [])
            ->where('t.entity_type_code = ?', 'catalog_product')
            ->columns(['hash' => $this->md5([
                'o.sort_order',
                "IFNULL(IF(s.value_id IS NOT NULL, s.value, d.value), '')",
            ])]);
        if ($ids !== null) {
            $select->where('o.option_id IN (?)', $ids);
        }

        return $this->hashes($select);
    }

    /**
     * @param int $storeId
     * @return array<int, string>
     */
    private function attributes(int $storeId): array
    {
        $connection = $this->connection();
        $parts = ['a.attribute_code', "IFNULL(l.value, IFNULL(a.frontend_label, ''))"];
        foreach (['a.frontend_input', 'a.source_model', 'a.frontend_model', 'c.position', 'c.is_searchable',
                     'c.is_filterable', 'c.is_filterable_in_search', 'c.is_visible_on_front'] as $column) {
            $parts[] = "IFNULL($column, '')";
        }
        // Verkter's own column, see ProductFeatures FeatureDefinitions.
        if ($connection->tableColumnExists($this->table('eav_attribute'), 'mm_format')) {
            $parts[] = "IFNULL(a.mm_format, '')";
        }

        return $this->hashes(
            $connection->select()
                ->from(['a' => $this->table('eav_attribute')], ['attribute_id'])
                ->joinInner(['c' => $this->table('catalog_eav_attribute')], 'c.attribute_id = a.attribute_id', [])
                ->joinInner(['t' => $this->table('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
                ->joinLeft(
                    ['l' => $this->table('eav_attribute_label')],
                    'l.attribute_id = a.attribute_id AND l.store_id = ' . $storeId,
                    []
                )
                ->where('t.entity_type_code = ?', 'catalog_product')
                ->columns(['hash' => $this->md5($parts)])
        );
    }

    /**
     * bradProducts shows the categories of the store view's category index, all but this one (CatalogGraphQl
     * ProductCategories)
     *
     * @param int $storeId
     * @return int
     */
    private function rootCategory(int $storeId): int
    {
        if (!isset($this->rootCategories[$storeId])) {
            $connection = $this->connection();
            $this->rootCategories[$storeId] = (int)$connection->fetchOne(
                $connection->select()
                    ->from(['s' => $this->table('store')], [])
                    ->joinInner(['g' => $this->table('store_group')], 'g.group_id = s.group_id', ['root_category_id'])
                    ->where('s.store_id = ?', $storeId)
            );
        }

        return $this->rootCategories[$storeId];
    }

    /**
     * Select values are one option id, multiselect values a comma-separated list. An option deleted from its
     * attribute leaves its id in the product's value, so every attribute with options is read.
     *
     * @param int[] $optionIds
     * @param int[] $productIds
     * @return int[]
     */
    private function productsWithOptions(array $optionIds, array $productIds): array
    {
        $options = array_flip($optionIds);

        return array_keys(array_filter(
            $this->optionsOf($productIds),
            static function (array $shown) use ($options): bool {
                return array_intersect_key($shown, $options) !== [];
            }
        ));
    }

    /**
     * @param int[] $productIds
     * @return array<int, array<int, int>> product id => its option ids as keys
     */
    private function optionsOf(array $productIds): array
    {
        $connection = $this->connection();
        $found = [];
        foreach ($this->attributesByType(['select', 'multiselect'], true) as $type => $attributeIds) {
            foreach ($connection->fetchAll(
                $connection->select()
                    ->from($this->table('catalog_product_entity_' . $type), ['entity_id', 'value'])
                    ->where('entity_id IN (?)', $productIds)
                    ->where('attribute_id IN (?)', $attributeIds)
                    ->where('value IS NOT NULL')
            ) as $row) {
                $productId = (int)$row['entity_id'];
                $found[$productId] = ($found[$productId] ?? [])
                    + array_flip(array_map('intval', explode(',', (string)$row['value'])));
            }
        }

        return $found;
    }

    /**
     * @param int[] $attributeIds
     * @param int[] $productIds
     * @return int[]
     */
    private function productsWithAttributes(array $attributeIds, array $productIds): array
    {
        $connection = $this->connection();
        $found = [];
        foreach ($this->attributesByType() as $type => $ids) {
            $ids = array_intersect($ids, $attributeIds);
            if (!empty($ids)) {
                $found[] = $connection->fetchCol(
                    $connection->select()
                        ->distinct()
                        ->from($this->table('catalog_product_entity_' . $type), ['entity_id'])
                        ->where('entity_id IN (?)', $productIds)
                        ->where('attribute_id IN (?)', $ids)
                );
            }
        }

        return array_values(array_unique(array_map('intval', array_merge([], ...$found))));
    }

    /**
     * @param string[] $inputs Frontend inputs, empty for all
     * @param bool $options Only attributes whose values are option ids. Visibility, status or a tax class are
     *     numbers too, with labels from their own source models: a renamed option with the same id is not theirs.
     * @return array<string, int[]> backend type => product attribute ids
     */
    private function attributesByType(array $inputs = [], bool $options = false): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(['a' => $this->table('eav_attribute')], ['attribute_id', 'backend_type'])
            ->joinInner(['t' => $this->table('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
            ->where('t.entity_type_code = ?', 'catalog_product')
            ->where('a.backend_type IN (?)', ['varchar', 'int', 'decimal', 'text', 'datetime']);
        if (!empty($inputs)) {
            $select->where('a.frontend_input IN (?)', $inputs);
        }
        if ($options) {
            // The options' own source, or the default one; another source that keeps options is told by its options.
            $select->where(
                "IFNULL(a.source_model, '') IN (?) OR a.attribute_id IN ("
                . $connection->select()->distinct()->from($this->table('eav_attribute_option'), ['attribute_id']) . ')',
                ['', Table::class]
            );
        }

        $byType = [];
        foreach ($connection->fetchPairs($select) as $attributeId => $type) {
            $byType[(string)$type][] = (int)$attributeId;
        }

        return $byType;
    }

    /**
     * @param string[] $parts SQL expressions, none of them NULL
     * @return Expression
     */
    private function md5(array $parts): Expression
    {
        return new Expression("MD5(CONCAT_WS('|', " . implode(', ', $parts) . '))');
    }

    /**
     * @param Select $select Of id and hash
     * @return array<int, string>
     */
    private function hashes(Select $select): array
    {
        return array_map('strval', $this->connection()->fetchPairs($select));
    }

    /**
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * @param string $table
     * @return string
     */
    private function table(string $table): string
    {
        return $this->resource->getTableName($table);
    }
}
