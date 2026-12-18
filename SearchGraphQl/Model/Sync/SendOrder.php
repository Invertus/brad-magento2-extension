<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\FlagManager;

/**
 * Whose products the catalog check sends next. Store views take turns batch by batch, and each goes on after
 * the last product it sent, so neither a store view nor a product waits forever behind a queue that fills up
 * again every night. A BradSearch store whose push failed, or a store view BradSearch did not read a batch for, rests
 * for a while, longer each time.
 */
class SendOrder
{
    private const FLAG = 'bradsearch_catalog_check_order';

    private const RETRY_SECONDS = 600;
    private const MAX_RETRY_SECONDS = 21600;

    /**
     * BradSearch takes 10 pushes a minute from a store: the catalog check uses at most half, real-time sync needs
     * the rest.
     */
    private const PUSH_SECONDS = 12;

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
     * @param array<int, string> $waiting store id => destination, for store views with products to send
     * @param int $now
     * @return int|null Null when every one of them rests
     */
    public function next(array $waiting, int $now): ?int
    {
        $order = $this->order();
        $ready = array_keys(array_filter($waiting, function (string $destination, int $storeId) use ($now): bool {
            return !$this->isResting($destination, $now) && !$this->isResting((string)$storeId, $now);
        }, ARRAY_FILTER_USE_BOTH));
        sort($ready);
        foreach ($ready as $storeId) {
            if ($storeId > $order['last']) {
                return $storeId;
            }
        }

        return $ready[0] ?? null;
    }

    /**
     * @param int $storeId
     * @return int The last product this store view's turn got to
     */
    public function after(int $storeId): int
    {
        return $this->order()['after'][$storeId] ?? 0;
    }

    /**
     * The turn is taken whatever becomes of the batch, so one that keeps failing does not hold up the rest
     *
     * @param int $storeId
     * @param int $lastProductId
     * @return void
     */
    public function taken(int $storeId, int $lastProductId): void
    {
        $order = $this->order();
        $order['last'] = $storeId;
        $order['after'][$storeId] = $lastProductId;
        $this->flagManager->saveFlag(self::FLAG, $order);
    }

    /**
     * @param string $of A destination or a store id
     * @param int $now
     * @return bool
     */
    public function isResting(string $of, int $now): bool
    {
        return $now < ($this->order()['failed'][$of]['until'] ?? 0);
    }

    /**
     * Rests as long as BradSearch asked, without counting a failure
     *
     * @param string $of A destination
     * @param int $until
     * @return void
     */
    public function rest(string $of, int $until): void
    {
        $order = $this->order();
        $order['failed'][$of] = ['times' => $order['failed'][$of]['times'] ?? 0, 'until' => $until];
        $this->flagManager->saveFlag(self::FLAG, $order);
    }

    /**
     * @param string $destination
     * @param int $now
     * @return void
     */
    public function pushed(string $destination, int $now): void
    {
        $order = $this->order();
        $order['pushed'][$destination] = $now;
        $this->flagManager->saveFlag(self::FLAG, $order);
    }

    /**
     * @param string $destination
     * @param int $now
     * @return bool
     */
    public function mayPush(string $destination, int $now): bool
    {
        $pushed = $this->order()['pushed'][$destination] ?? null;

        return $pushed === null || $now >= $pushed + self::PUSH_SECONDS;
    }

    /**
     * @param string $of A destination that did not take a push, or the id of a store view that did not read one
     * @param int $now
     * @return void
     */
    public function failed(string $of, int $now): void
    {
        $order = $this->order();
        $times = ($order['failed'][$of]['times'] ?? 0) + 1;
        $wait = min(self::MAX_RETRY_SECONDS, self::RETRY_SECONDS * 2 ** min($times - 1, 10));
        $order['failed'][$of] = ['times' => $times, 'until' => $now + $wait];
        $this->flagManager->saveFlag(self::FLAG, $order);
    }

    /**
     * @param string $of A destination or a store id
     * @return void
     */
    public function succeeded(string $of): void
    {
        $order = $this->order();
        if (isset($order['failed'][$of])) {
            unset($order['failed'][$of]);
            $this->flagManager->saveFlag(self::FLAG, $order);
        }
    }

    /**
     * @return array{last: int, after: array<int, int>, failed: array<int|string, array{times: int, until: int}>, pushed: array<string, int>}
     */
    private function order(): array
    {
        $order = $this->flagManager->getFlagData(self::FLAG);

        return (is_array($order) ? $order : []) + ['last' => 0, 'after' => [], 'failed' => [], 'pushed' => []];
    }
}
