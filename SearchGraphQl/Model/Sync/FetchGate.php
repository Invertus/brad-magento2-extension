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
 * BradSearch reads a batch once per language, one after the other, and does not say which read is the last. So
 * the gate stays closed after a read for as long as the batch has taken so far: every read of it is followed
 * by at least as much time for the next.
 */
class FetchGate
{
    private const FLAG_BATCH = 'bradsearch_catalog_check_batch';

    /**
     * A flag of its own: a late read of an earlier batch then cannot overwrite the batch being sent.
     */
    private const FLAG_READ = 'bradsearch_catalog_check_read';
    private const FLAG_FULL_SYNC = 'bradsearch_catalog_check_full_sync';

    /**
     * A batch BradSearch never reads (a failed push or job, a product limit) must not stop the check for good.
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
        if ($batch === null) {
            return true;
        }
        $readAt = $this->read($batch)['read_at'];
        if ($readAt === null) {
            return $now - $batch['sent_at'] >= self::GIVE_UP_SECONDS;
        }

        return $now - $readAt >= $readAt - $batch['sent_at'];
    }

    /**
     * Close before the push: BradSearch can start reading before the push has returned
     *
     * @param int[] $productIds
     * @param int $now
     * @return void
     */
    public function close(array $productIds, int $now): void
    {
        $this->flagManager->saveFlag(self::FLAG_BATCH, [
            'id' => bin2hex(random_bytes(8)),
            'product_ids' => array_values(array_unique(array_map('intval', $productIds))),
            'sent_at' => $now,
        ]);
    }

    /**
     * BradSearch did not take the last batch, so it will not read it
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
        if ($batch === null || array_intersect($batch['product_ids'], $productIds) === []) {
            return;
        }

        $read = $this->read($batch);
        $left = array_values(array_diff($read['left'][$storeId] ?? $batch['product_ids'], $productIds));
        $read['left'][$storeId] = $left;
        if ($left === []) {
            $read['read_at'] = $now;
        }
        $this->flagManager->saveFlag(self::FLAG_READ, $read);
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
     * @param array{id: string, product_ids: int[], sent_at: int} $batch
     * @return array{id: string, left: array<int, int[]>, read_at: int|null} What was read of this batch
     */
    private function read(array $batch): array
    {
        $read = $this->flag(self::FLAG_READ);

        return $read !== null && $read['id'] === $batch['id']
            ? $read
            : ['id' => $batch['id'], 'left' => [], 'read_at' => null];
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
