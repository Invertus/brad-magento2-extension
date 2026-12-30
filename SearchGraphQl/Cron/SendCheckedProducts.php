<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Cron;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use BradSearch\SearchGraphQl\Model\Sync\FetchGate;
use BradSearch\SearchGraphQl\Model\Sync\ProductRelations;
use BradSearch\SearchGraphQl\Model\Sync\SendOrder;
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
     * The longest wait BradSearch can ask for after refusing a push for coming too often: the rest after a failure
     */
    private const MAX_RATE_LIMIT_WAIT = 600;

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
     * @var ProductRelations
     */
    private ProductRelations $productRelations;

    /**
     * @var WebhookNotifier
     */
    private WebhookNotifier $webhookNotifier;

    /**
     * @var FetchGate
     */
    private FetchGate $gate;

    /**
     * @var SendOrder
     */
    private SendOrder $order;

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
     * @param ProductRelations $productRelations
     * @param WebhookNotifier $webhookNotifier
     * @param FetchGate $gate
     * @param SendOrder $order
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     * @param int $runSeconds
     */
    public function __construct(
        CatalogCheckStores $stores,
        CatalogCheckQueue $queue,
        ChangeFilter $changeFilter,
        ProductRelations $productRelations,
        WebhookNotifier $webhookNotifier,
        FetchGate $gate,
        SendOrder $order,
        LockManagerInterface $lockManager,
        LoggerInterface $logger,
        int $runSeconds = self::RUN_SECONDS
    ) {
        $this->stores = $stores;
        $this->queue = $queue;
        $this->changeFilter = $changeFilter;
        $this->productRelations = $productRelations;
        $this->webhookNotifier = $webhookNotifier;
        $this->gate = $gate;
        $this->order = $order;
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
            $storeIds = $this->stores->sending();
            $destinations = [];
            foreach ($storeIds as $storeId) {
                $destinations[$storeId] = $this->webhookNotifier->destination($storeId);
            }
            $end = time() + $this->runSeconds;
            do {
                // Waited for also when every store with products waiting was pushed only seconds ago
                $storeId = $this->nextStore($destinations, false);
                while (!$this->gate->isOpen(time())
                    || ($storeId !== null && $this->nextStore($destinations) === null)) {
                    if ($storeId === null || time() >= $end) {
                        return;
                    }
                    sleep(1);
                }
                $this->settle();
                $storeId = $this->nextStore($destinations);
                if ($storeId === null) {
                    return;
                }
                $this->sendNext($storeId, $destinations);
            } while (time() < $end);
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch Catalog check: Sending failed, will retry', ['error' => $e->getMessage()]);
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * What came of the last batch. BradSearch took it, so its hashes are stored; where it did not read it after all,
     * the products are queued again and their hashes forgotten. Such a store view rests before its next batch, and the
     * others do not wait for it until then.
     *
     * @return void
     */
    private function settle(): void
    {
        $deletedIds = $this->gate->deleted();
        foreach ($this->gate->unread() as $storeId => $productIds) {
            if (empty($productIds)) {
                $this->order->succeeded((string)$storeId);
                continue;
            }
            $this->logger->warning(
                'BradSearch Catalog check: BradSearch did not read the last batch for this store view, sending it '
                . 'again later. Does the BradSearch application have this store view?',
                ['store_id' => $storeId, 'product_count' => count($productIds)]
            );
            $this->queue->add($storeId, array_values(array_diff($productIds, $deletedIds)), true);
            $this->queue->addDeleted($storeId, array_values(array_intersect($productIds, $deletedIds)));
            $this->changeFilter->forget($productIds, $storeId);
            $this->order->failed((string)$storeId, time());
        }
        $this->gate->reopen();
    }

    /**
     * @param array<int, string> $destinations store id => destination
     * @param bool $paced Whether a store pushed less than a few seconds ago waits
     * @return int|null
     */
    private function nextStore(array $destinations, bool $paced = true): ?int
    {
        $waiting = array_intersect_key($destinations, array_flip($this->queue->waiting(array_keys($destinations))));
        if ($paced) {
            $waiting = array_filter($waiting, function (string $destination): bool {
                return $this->order->mayPush($destination, time());
            });
        }

        return $this->order->next($waiting, time());
    }

    /**
     * One store's failure must not stop the others, so it is noted and its products stay queued
     *
     * @param int $storeId
     * @param array<int, string> $destinations store id => destination
     * @return void
     */
    private function sendNext(int $storeId, array $destinations): void
    {
        $destination = $destinations[$storeId];
        // Store views with one webhook and token are one store in BradSearch: a push from any of them makes
        // it read every language, so the batch goes once for all of them.
        $storeIds = array_values(array_filter(
            array_keys($destinations, $destination, true),
            function (int $storeId): bool {
                return !$this->order->isResting((string)$storeId, time());
            }
        ));
        $wait = null;
        try {
            $next = $this->queue->next($storeId, $this->order->after($storeId), $storeIds, self::BATCH_SIZE);
            if (empty($next[$storeId])) {
                return;
            }
            $this->order->taken($storeId, max(array_keys($next[$storeId])));
            $sent = $this->send($storeId, $next, $storeIds, $destination);
            // Read here: after an error before the push it would be an earlier push's.
            $wait = $sent ? null : $this->webhookNotifier->rateLimitWait();
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch Catalog check: A batch could not be sent, will retry', [
                'store_id' => $storeId,
                'error' => $e->getMessage()
            ]);
            $sent = false;
        }

        if ($sent) {
            $this->order->succeeded($destination);
        } elseif ($wait !== null) {
            $this->order->rest($destination, time() + min(self::MAX_RATE_LIMIT_WAIT, $wait));
        } else {
            $this->order->failed($destination, time());
        }
    }

    /**
     * @param int $storeId
     * @param array<int, array<int, array{forced: bool, deleted: bool, token: string}>> $next From the queue
     * @param int[] $storeIds Store views BradSearch reads the push for
     * @param string $destination
     * @return bool False when the push failed
     */
    private function send(int $storeId, array $next, array $storeIds, string $destination): bool
    {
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
            $claims = [];
            foreach ($filtered as $id => $result) {
                // Before the claim: once a child's new hash can be stored nothing else tells its parent changed.
                $this->queueParents($id, $result['moved_for_parents'], $productIds);
                $claims[$id] = $this->changeFilter->claim($result['stored'], $result['hashes'], $id);
            }
            $this->gate->close($productIds, $this->deletedAmong($next, $productIds), $storeIds, time());
            $this->order->pushed($destination, time());
            if (!$this->webhookNotifier->notify($productIds, $storeId, 0, true)) {
                // After a timeout BradSearch may be reading the batch all the same, so the gate stays closed then.
                if ($this->webhookNotifier->wasRefused()) {
                    $this->gate->reopen();
                }
                return false;
            }
            foreach ($filtered as $id => $result) {
                $this->changeFilter->store($result['hashes'], $id, $claims[$id]);
            }
        }
        $this->queue->remove(
            array_keys($next),
            array_values(array_unique(array_merge([], ...array_map('array_keys', array_values($next))))),
            array_values(array_unique(array_merge([], ...array_map(static function (array $marks): array {
                return array_column($marks, 'token');
            }, array_values($next)))))
        );

        return true;
    }

    /**
     * @param array<int, array<int, array{forced: bool, deleted: bool, token: string}>> $next
     * @param int[] $productIds
     * @return int[]
     */
    private function deletedAmong(array $next, array $productIds): array
    {
        $deleted = array_map(static function (array $marks): array {
            return array_keys(array_filter($marks, static function (array $mark): bool {
                return $mark['deleted'];
            }));
        }, array_values($next));

        return array_values(array_intersect($productIds, array_merge([], ...$deleted)));
    }

    /**
     * A bundle's, grouped or configurable product's price comes from its children, but its hash holds only
     * their ids. Real-time sync marks the parents when it sends a child; a child that changed after the check
     * queued it and is sent from here is never seen changed by real-time sync. Queued, not marked to resend:
     * here they wait their turn.
     *
     * @param int $storeId
     * @param int[] $moved Products where something moved that a parent uses
     * @param int[] $productIds The whole batch
     * @return void
     */
    private function queueParents(int $storeId, array $moved, array $productIds): void
    {
        $parents = array_merge([], ...array_values($this->productRelations->parentsOf($moved)));
        $this->queue->add($storeId, array_values(array_unique(array_diff($parents, $productIds))), true);
    }
}
