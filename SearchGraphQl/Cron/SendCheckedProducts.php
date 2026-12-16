<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Cron;

use BradSearch\SearchGraphQl\Model\Config\Source\CatalogCheckMode;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use BradSearch\SearchGraphQl\Model\Sync\FetchGate;
use BradSearch\SearchGraphQl\Model\Sync\WebhookNotifier;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends what the nightly catalog check found, one small batch at a time for the whole shop: the next one goes
 * only after BradSearch has read the last one back, see FetchGate.
 */
class SendCheckedProducts
{
    private const LOCK = 'bradsearch_catalog_check_send';

    private const BATCH_SIZE = 100;

    /**
     * Under a minute, so a run ends before the next one is due.
     */
    private const RUN_SECONDS = 50;

    /**
     * @var CatalogCheckStores
     */
    private CatalogCheckStores $stores;

    /**
     * @var CatalogCheckQueue
     */
    private CatalogCheckQueue $queue;

    /**
     * @var ChangeFilter
     */
    private ChangeFilter $changeFilter;

    /**
     * @var WebhookNotifier
     */
    private WebhookNotifier $webhookNotifier;

    /**
     * @var FetchGate
     */
    private FetchGate $gate;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var int
     */
    private int $runSeconds;

    /**
     * @param CatalogCheckStores $stores
     * @param CatalogCheckQueue $queue
     * @param ChangeFilter $changeFilter
     * @param WebhookNotifier $webhookNotifier
     * @param FetchGate $gate
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     * @param int $runSeconds
     */
    public function __construct(
        CatalogCheckStores $stores,
        CatalogCheckQueue $queue,
        ChangeFilter $changeFilter,
        WebhookNotifier $webhookNotifier,
        FetchGate $gate,
        LockManagerInterface $lockManager,
        LoggerInterface $logger,
        int $runSeconds = self::RUN_SECONDS
    ) {
        $this->stores = $stores;
        $this->queue = $queue;
        $this->changeFilter = $changeFilter;
        $this->webhookNotifier = $webhookNotifier;
        $this->gate = $gate;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
        $this->runSeconds = $runSeconds;
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return;
        }

        try {
            $storeIds = $this->stores->inMode(CatalogCheckMode::SEND);
            $end = time() + $this->runSeconds;
            while (($storeId = $this->queue->firstStore($storeIds)) !== null) {
                while (!$this->gate->isOpen(time())) {
                    if (time() >= $end) {
                        return;
                    }
                    sleep(1);
                }
                if (!$this->sendNext($storeId, $storeIds) || time() >= $end) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch Catalog check: Sending failed, will retry', ['error' => $e->getMessage()]);
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * @param int $storeId
     * @param int[] $storeIds
     * @return bool False when the push failed
     */
    private function sendNext(int $storeId, array $storeIds): bool
    {
        // Store views with one webhook and token are one store in BradSearch: a push from any of them makes
        // it read every language, so the batch goes once for all of them.
        $destination = $this->webhookNotifier->destination($storeId);
        $storeIds = array_values(array_filter($storeIds, function (int $id) use ($destination): bool {
            return $this->webhookNotifier->destination($id) === $destination;
        }));
        $next = $this->queue->next($storeId, $storeIds, self::BATCH_SIZE);
        $tokens = array_values(array_unique(array_merge([], ...array_map(static function (array $marks): array {
            return array_column($marks, 'token');
        }, array_values($next)))));

        // Hashed again: real-time sync may have sent some of them since the check.
        $filtered = $this->changeFilter->filter(
            array_map('array_keys', $next),
            array_map(static function (array $marks): array {
                return array_keys(array_filter($marks, static function (array $mark): bool {
                    return $mark['forced'];
                }));
            }, $next)
        );

        $productIds = array_values(array_unique(array_merge([], ...array_column($filtered, 'changed'))));
        if (!empty($productIds)) {
            $this->gate->close($productIds, time());
            if (!$this->webhookNotifier->notify($productIds, $storeId, 0, true)) {
                // The gate stays closed: after a timeout BradSearch may be reading the batch all the same.
                return false;
            }
            foreach ($filtered as $id => $result) {
                $this->changeFilter->store($result['hashes'], $id);
            }
        }
        $this->queue->remove($storeIds, array_keys($next[$storeId]), $tokens);

        return true;
    }
}
