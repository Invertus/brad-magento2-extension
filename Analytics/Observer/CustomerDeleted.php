<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Observer;

use BradSearch\Analytics\Model\ShopperDeletions\Endpoint;
use BradSearch\Analytics\Model\ShopperDeletions\Outbox;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

// Queues the deletion for BradSearch; the cron job sends it, so the delete never waits for a call.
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
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param Endpoint $endpoint
     * @param Outbox $outbox
     * @param LoggerInterface $logger
     */
    public function __construct(Endpoint $endpoint, Outbox $outbox, LoggerInterface $logger)
    {
        $this->endpoint = $endpoint;
        $this->outbox = $outbox;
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

            $now = gmdate('Y-m-d H:i:s');

            // The customer's website stores, or every store when accounts are shared globally.
            foreach ($this->storesToNotify($customer->getSharedStoreIds()) as $storeId) {
                $this->outbox->add($customerId, $storeId, $now);
            }
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch: Failed to queue customer deletion', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * One store per distinct BradSearch URL and token.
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
