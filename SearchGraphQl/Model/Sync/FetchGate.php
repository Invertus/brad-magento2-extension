<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\FlagManager;

/**
 * Lets the nightly catalog check send its next batch only once BradSearch has read the last one back.
 *
 * Each push makes BradSearch read its products from this shop. Sent faster than they are read, the pushes
 * would be read by several requests at the same time, and the check must not add parallel load.
 *
 * BradSearch reads a batch once per language, one after another, and the shop cannot tell which read is the
 * last. So after each read the gate stays closed for as long as the batch has taken so far: long enough
 * for one more read of the same length.
 */
class FetchGate
{
    private const FLAG = 'bradsearch_catalog_check_batch';

    /**
     * A batch BradSearch never reads (a failed push or job, a product limit) must not stop the check for good.
     */
    private const GIVE_UP_SECONDS = 1800;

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
        $batch = $this->batch();
        if ($batch === null) {
            return true;
        }
        if ($batch['read_at'] === null) {
            return $now - $batch['sent_at'] >= self::GIVE_UP_SECONDS;
        }

        return $now - $batch['read_at'] >= $batch['read_at'] - $batch['sent_at'];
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
        $this->flagManager->saveFlag(self::FLAG, ['ids' => $this->key($productIds), 'sent_at' => $now, 'read_at' => null]);
    }

    /**
     * BradSearch has read these products. Other reads (real-time sync, full sync pages) name other products
     * and change nothing.
     *
     * @param int[] $productIds The ids the request named
     * @param int $now
     * @return void
     */
    public function noteRead(array $productIds, int $now): void
    {
        $batch = $this->batch();
        if ($batch !== null && $batch['ids'] === $this->key($productIds)) {
            $this->flagManager->saveFlag(self::FLAG, ['read_at' => $now] + $batch);
        }
    }

    /**
     * @return array{ids: string, sent_at: int, read_at: int|null}|null
     */
    private function batch(): ?array
    {
        $batch = $this->flagManager->getFlagData(self::FLAG);

        return is_array($batch) ? $batch : null;
    }

    /**
     * @param int[] $productIds
     * @return string
     */
    private function key(array $productIds): string
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        sort($productIds);

        return (string)hash('sha256', implode(',', $productIds));
    }
}
