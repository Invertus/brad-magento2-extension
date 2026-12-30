<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Observer;

use BradSearch\Analytics\Model\ShopperDeletions\CustomerOrders;
use BradSearch\Analytics\Model\ShopperDeletions\Endpoint;
use BradSearch\Analytics\Model\ShopperDeletions\Outbox;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

// Runs before the delete in its transaction: the orders still name the customer, and a rollback drops the row.
class CustomerDeleted implements ObserverInterface
{
    /**
     * @var Endpoint
     */
    private Endpoint $endpoint;

    /**
     * @var Outbox
     */
    private Outbox $outbox;

    /**
     * @var CustomerOrders
     */
    private CustomerOrders $customerOrders;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param Endpoint $endpoint
     * @param Outbox $outbox
     * @param CustomerOrders $customerOrders
     * @param LoggerInterface $logger
     */
    public function __construct(Endpoint $endpoint, Outbox $outbox, CustomerOrders $customerOrders, LoggerInterface $logger)
    {
        $this->endpoint = $endpoint;
        $this->outbox = $outbox;
        $this->customerOrders = $customerOrders;
        $this->logger = $logger;
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $customerId = 0;

        try {
            $customer = $observer->getEvent()->getData('customer');
            $customerId = $customer ? (int) $customer->getId() : 0;

            if ($customerId <= 0) {
                return;
            }

            $stores = $this->storesToNotify($customer->getSharedStoreIds());

            if ($stores === []) {
                return;
            }

            $now = gmdate('Y-m-d H:i:s');
            $orderIds = $this->customerOrders->idsOf($customerId);

            foreach ($stores as $storeId) {
                $this->outbox->add($customerId, $storeId, $now, $orderIds);
            }
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch: Failed to queue customer deletion', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * One store per distinct BradSearch URL and token; the customer's website stores, or all when accounts are global.
     *
     * @param array<int|string> $storeIds
     * @return int[]
     */
    private function storesToNotify(array $storeIds): array
    {
        $stores = [];

        foreach ($storeIds as $storeId) {
            $target = $this->endpoint->forStore((int) $storeId);

            if ($target === null) {
                continue;
            }

            $key = $target['url'] . ' ' . $target['token'];
            $stores[$key] = $stores[$key] ?? (int) $storeId;
        }

        return array_values($stores);
    }
}
