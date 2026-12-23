<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\FlagManager;

/**
 * Says when the catalog check may send its next batch: after BradSearch has read the last one, and never while
 * it reads the whole catalog. Without it BradSearch would read several batches at once, or a batch next to a
 * full sync's pages, and the shop would serve more requests side by side than before the check.
 *
 * BradSearch reads a batch once per language, one after the other. So the gate opens once every store view the batch
 * is for has read it, and then stays closed for as long as the batch has taken: it may read a language whose store
 * view the check does not send for too.
 */
class FetchGate
{
    private const FLAG_BATCH = 'bradsearch_catalog_check_batch';

    /**
     * A flag per store view: a late read of an earlier batch then cannot overwrite the batch being sent, and two
     * languages read at once cannot overwrite each other's.
     */
    private const FLAG_READ_PREFIX = 'bradsearch_catalog_check_read_';
    private const FLAG_FULL_SYNC = 'bradsearch_catalog_check_full_sync';

    /**
     * A batch BradSearch never reads (a failed job, a store view it does not know) must not stop the check for good.
     * What was not read is sent again, see unread().
     */
    private const GIVE_UP_SECONDS = 1800;

    /**
     * Longer than the slowest catalog page: a full sync reads the next one right after it.
     */
    private const FULL_SYNC_SECONDS = 300;

    /**
     * Pages come every few seconds; not each of them needs a write.
     */
    private const FULL_SYNC_NOTE_SECONDS = 30;

    /**
     * @var FlagManager
     */
    private FlagManager $flagManager;

    /**
     * @param FlagManager $flagManager
     */
    public function __construct(FlagManager $flagManager)
    {
        $this->flagManager = $flagManager;
    }

    /**
     * @param int $now
     * @return bool
     */
    public function isOpen(int $now): bool
    {
        if ($now - (int)$this->flagManager->getFlagData(self::FLAG_FULL_SYNC) < self::FULL_SYNC_SECONDS) {
            return false;
        }

        $batch = $this->flag(self::FLAG_BATCH);
        if ($batch === null || $now - $batch['sent_at'] >= self::GIVE_UP_SECONDS) {
            return true;
        }
        $readAt = $batch['sent_at'];
        foreach ($batch['store_ids'] as $storeId) {
            $read = $this->read($batch, $storeId);
            if ($read['read_at'] === null) {
                return false;
            }
            $readAt = max($readAt, $read['read_at']);
        }

        return $now - $readAt >= $readAt - $batch['sent_at'];
    }

    /**
     * Close before the push: BradSearch can start reading before the push has returned
     *
     * @param int[] $productIds
     * @param int[] $deletedIds Of them, the ones sent because they are gone from the catalog
     * @param int[] $storeIds Store views BradSearch is to read them for
     * @param int $now
     * @return void
     */
    public function close(array $productIds, array $deletedIds, array $storeIds, int $now): void
    {
        $this->flagManager->saveFlag(self::FLAG_BATCH, [
            'id' => bin2hex(random_bytes(8)),
            'product_ids' => array_values(array_unique(array_map('intval', $productIds))),
            'deleted_ids' => $deletedIds,
            'store_ids' => $storeIds,
            'sent_at' => $now,
        ]);
    }

    /**
     * @return array<int, int[]> For each store view of the last batch, the products BradSearch has not read; empty
     *         when there is no batch to look at any more
     */
    public function unread(): array
    {
        $batch = $this->flag(self::FLAG_BATCH);
        $unread = [];
        foreach ($batch['store_ids'] ?? [] as $storeId) {
            $unread[$storeId] = $this->read($batch, $storeId)['left'];
        }

        return $unread;
    }

    /**
     * @return int[] Of the last batch, the products that were sent as deleted
     */
    public function deleted(): array
    {
        return $this->flag(self::FLAG_BATCH)['deleted_ids'] ?? [];
    }

    /**
     * There is nothing more to wait for: BradSearch did not take the last batch, or what came of it is handled
     *
     * @return void
     */
    public function reopen(): void
    {
        $this->flagManager->deleteFlag(self::FLAG_BATCH);
    }

    /**
     * BradSearch has read these products for one store view. It may read a batch in parts or together with
     * products reported by real-time sync, so the batch counts as read once the store view's reads cover it.
     *
     * @param int $storeId
     * @param int[] $productIds The ids the request named
     * @param int $now
     * @return void
     */
    public function noteRead(int $storeId, array $productIds, int $now): void
    {
        $batch = $this->flag(self::FLAG_BATCH);
        if ($batch === null || !in_array($storeId, $batch['store_ids'], true)
            || array_intersect($batch['product_ids'], $productIds) === []
        ) {
            return;
        }

        $read = $this->read($batch, $storeId);
        if ($read['read_at'] !== null) {
            return;
        }
        $read['left'] = array_values(array_diff($read['left'], $productIds));
        $read['read_at'] = $read['left'] === [] ? $now : null;
        $this->flagManager->saveFlag(self::FLAG_READ_PREFIX . $storeId, $read);
    }

    /**
     * BradSearch has read a page of the whole catalog
     *
     * @param int $now
     * @return void
     */
    public function noteFullSyncPage(int $now): void
    {
        if ($now - (int)$this->flagManager->getFlagData(self::FLAG_FULL_SYNC) >= self::FULL_SYNC_NOTE_SECONDS) {
            $this->flagManager->saveFlag(self::FLAG_FULL_SYNC, $now);
        }
    }

    /**
     * @param array<string, mixed> $batch
     * @param int $storeId
     * @return array{id: string, left: int[], read_at: int|null} What this store view has read of the batch
     */
    private function read(array $batch, int $storeId): array
    {
        $read = $this->flag(self::FLAG_READ_PREFIX . $storeId);

        return $read !== null && $read['id'] === $batch['id']
            ? $read
            : ['id' => $batch['id'], 'left' => $batch['product_ids'], 'read_at' => null];
    }

    /**
     * @param string $code
     * @return array<string, mixed>|null
     */
    private function flag(string $code): ?array
    {
        $data = $this->flagManager->getFlagData($code);

        return is_array($data) ? $data : null;
    }
}
