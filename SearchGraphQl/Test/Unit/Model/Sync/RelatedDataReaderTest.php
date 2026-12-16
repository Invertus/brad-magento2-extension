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
use PHPUnit\Framework\TestCase;

/**
 * The queries themselves run against a real database in CatalogCheckTest (integration)
 */
class RelatedDataReaderTest extends TestCase
{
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
}
