<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\FlagManager;

/**
 * Products a catalog check could not look at, with the changes outside the products they may have missed: a
 * renamed category, a store-wide setting. The next check handles those for these products only, instead of
 * finding the same change in the whole catalog again every night.
 */
class FailedRanges
{
    private const FLAG_PREFIX = 'bradsearch_catalog_check_failed_';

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
     * @param int $storeId
     * @return array<int, array{from: int, to: int, names: array<string, int[]>, forced: bool}>
     */
    public function get(int $storeId): array
    {
        $ranges = $this->flagManager->getFlagData(self::FLAG_PREFIX . $storeId);

        return is_array($ranges) ? $ranges : [];
    }

    /**
     * @param int $storeId
     * @param array<int, int> $failed First id => last id of what this check could not look at
     * @param array<string, int[]> $names Type => changed entries of this check
     * @param bool $forced Whether this check was to send the whole store view
     * @return void
     */
    public function replace(int $storeId, array $failed, array $names, bool $forced): void
    {
        $names = array_filter($names);
        $before = $this->get($storeId);
        $ranges = [];
        foreach ($failed as $from => $to) {
            if ($names !== [] || $forced) {
                $ranges[] = ['from' => $from, 'to' => $to, 'names' => $names, 'forced' => $forced];
            }
            foreach ($before as $range) {
                if ($range['from'] <= $to && $range['to'] >= $from) {
                    $ranges[] = ['from' => max($from, $range['from']), 'to' => min($to, $range['to'])] + $range;
                }
            }
        }

        if ($ranges !== $before) {
            $this->flagManager->saveFlag(self::FLAG_PREFIX . $storeId, $ranges);
        }
    }

    /**
     * @param int $storeId
     * @return void
     */
    public function clear(int $storeId): void
    {
        $this->flagManager->deleteFlag(self::FLAG_PREFIX . $storeId);
    }
}
