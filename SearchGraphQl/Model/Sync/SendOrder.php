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
 * again every night. A BradSearch store whose push failed is left alone for a while, longer each time.
 */
class SendOrder
{
    private const FLAG = 'bradsearch_catalog_check_order';

    private const RETRY_SECONDS = 600;
    private const MAX_RETRY_SECONDS = 21600;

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
     * @return int|null Null when every one of them waits for its retry
     */
    public function next(array $waiting, int $now): ?int
    {
        $order = $this->order();
        $ready = array_keys(array_filter($waiting, static function (string $destination) use ($order, $now): bool {
            return $now >= ($order['failed'][$destination]['until'] ?? 0);
        }));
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
     * @param string $destination
     * @param int $now
     * @return void
     */
    public function failed(string $destination, int $now): void
    {
        $order = $this->order();
        $times = ($order['failed'][$destination]['times'] ?? 0) + 1;
        $wait = min(self::MAX_RETRY_SECONDS, self::RETRY_SECONDS * 2 ** min($times - 1, 10));
        $order['failed'][$destination] = ['times' => $times, 'until' => $now + $wait];
        $this->flagManager->saveFlag(self::FLAG, $order);
    }

    /**
     * @param string $destination
     * @return void
     */
    public function succeeded(string $destination): void
    {
        $order = $this->order();
        if (isset($order['failed'][$destination])) {
            unset($order['failed'][$destination]);
            $this->flagManager->saveFlag(self::FLAG, $order);
        }
    }

    /**
     * @return array{last: int, after: array<int, int>, failed: array<string, array{times: int, until: int}>}
     */
    private function order(): array
    {
        $order = $this->flagManager->getFlagData(self::FLAG);

        return (is_array($order) ? $order : []) + ['last' => 0, 'after' => [], 'failed' => []];
    }
}
