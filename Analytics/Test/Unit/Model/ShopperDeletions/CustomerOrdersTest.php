<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Model\ShopperDeletions;

use BradSearch\Analytics\Model\ShopperDeletions\CustomerOrders;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class CustomerOrdersTest extends TestCase
{
    public function testReadsTheEntityIdsOfTheCustomersOrders(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())->method('from')->with('sales_order', ['entity_id'])->willReturnSelf();
        $select->expects($this->once())->method('where')->with('customer_id = ?', 42)->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->with($select)->willReturn(['1001', '1002']);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->with('sales')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->assertSame([1001, 1002], (new CustomerOrders($resource))->idsOf(42));
    }
}
