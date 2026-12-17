<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\RelatedDataReader;
use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

/**
 * The queries themselves run against a real database in CatalogCheckTest (integration)
 */
class RelatedDataReaderTest extends TestCase
{
    /** @var array<string, array<int, array<string, string>>> table => rows */
    private array $tables = [];

    /** @var array<string, array<string, mixed>> table => condition => value */
    private array $wheres = [];

    /** @var string[] Conditions of the joins */
    private array $joins = [];

    public function testAStoreViewWithoutACategoryIndexTableShowsNoCategories(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('isTableExists')->with('index_store3')->willReturn(false);
        $connection->expects($this->never())->method('fetchCol');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $tables = $this->createMock(TableMaintainer::class);
        $tables->method('getMainTable')->with(3)->willReturn('index_store3');

        $this->assertSame(
            [],
            (new RelatedDataReader($resource, $tables))->productsUsing(RelatedDataReader::CATEGORY, [2], [10], 3)
        );
    }

    public function testACategoryIsReadAsTheStoreViewShowsIt(): void
    {
        $this->reader()->names(RelatedDataReader::CATEGORY, 3, [2]);

        $conditions = implode(' ', $this->joins);
        $this->assertStringContainsString('d_name.store_id = 0', $conditions);
        $this->assertStringContainsString('s_name.store_id = 3', $conditions);
    }

    public function testOptionsOfDropdownsAndOfMultiselectsAreRead(): void
    {
        $this->reader()->shownBy(RelatedDataReader::OPTION, [10], 1);

        $inputs = array_merge(...array_column($this->wheres, 'a.frontend_input IN (?)'));
        $this->assertContains('select', $inputs);
        $this->assertContains('multiselect', $inputs);
    }

    public function testAProductsParentsUseItsTierPricesAndNotItsUrls(): void
    {
        $this->tables = ['url_rewrite' => [['owner' => '10', 'request_path' => 'a']]];
        $before = $this->rows();
        $this->assertSame(32, strlen($before));
        $this->assertSame(0, $this->wheres['url_rewrite']['redirect_type = ?'], 'a redirect is not the URL');
        $this->assertSame(1, $this->wheres['url_rewrite']['store_id = ?']);
        $this->assertFalse(RelatedDataReader::movedForParents($before, $this->rows()));

        $this->tables['url_rewrite'] = [['owner' => '10', 'request_path' => 'b']];
        $otherUrl = $this->rows();
        $this->assertNotSame($before, $otherUrl);
        $this->assertFalse(RelatedDataReader::movedForParents($before, $otherUrl));

        $this->tables['catalog_product_entity_tier_price'] = [['owner' => '10', 'qty' => '5', 'value' => '9.00']];
        $this->assertTrue(RelatedDataReader::movedForParents($otherUrl, $this->rows()));
    }

    private function rows(): string
    {
        return $this->reader()->productRows([10], [1])[1][10];
    }

    private function reader(): RelatedDataReader
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('isTableExists')->willReturn(true);
        $connection->method('select')->willReturnCallback(function (): Select {
            $table = '';
            $select = $this->createMock(Select::class);
            $select->method('from')->willReturnCallback(static function ($name) use (&$table, $select): Select {
                $table = is_array($name) ? (string)reset($name) : $name;
                return $select;
            });
            $select->method('where')->willReturnCallback(
                function (string $condition, $value) use (&$table, $select): Select {
                    $this->wheres[$table][$condition] = $value;
                    return $select;
                }
            );
            foreach (['joinInner', 'joinLeft'] as $join) {
                $select->method($join)->willReturnCallback(function ($name, string $condition) use ($select): Select {
                    $this->joins[] = $condition;
                    return $select;
                });
            }
            $select->method('columns')->willReturnSelf();
            $select->method('distinct')->willReturnSelf();
            $select->method('__toString')->willReturnCallback(static function () use (&$table): string {
                return $table;
            });
            return $select;
        });
        $connection->method('fetchAll')->willReturnCallback(function (Select $select): array {
            return $this->tables[(string)$select] ?? [];
        });
        $connection->method('fetchPairs')->willReturn([]);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new RelatedDataReader($resource, $this->createMock(TableMaintainer::class));
    }
}
