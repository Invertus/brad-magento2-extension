<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model\ShopperDeletions;

use Magento\Framework\App\ResourceConnection;

class CustomerOrders
{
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
     * The order entity ids, the id the order-paid event sends as order_id.
     *
     * @return int[]
     */
    public function idsOf(int $customerId): array
    {
        $connection = $this->resource->getConnection('sales');

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('sales_order', 'sales'), ['entity_id'])
                ->where('customer_id = ?', $customerId)
                ->order('entity_id ASC')
        ));
    }
}
