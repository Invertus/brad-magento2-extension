<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\FlagManager;

/**
 * Which store views have had bradsearch:catalog-check:baseline. Without it the check cannot tell a change from
 * a product it has never seen, and in send mode it would send the whole catalog in small batches.
 *
 * A new or removed attribute provider changes every product's hash, so it needs a new baseline too.
 */
class CatalogCheckBaselines
{
    private const FLAG_PREFIX = 'bradsearch_catalog_check_baseline_';

    /**
     * @var FlagManager
     */
    private FlagManager $flagManager;

    /**
     * @var ChangeFilter
     */
    private ChangeFilter $changeFilter;

    /**
     * @param FlagManager $flagManager
     * @param ChangeFilter $changeFilter
     */
    public function __construct(FlagManager $flagManager, ChangeFilter $changeFilter)
    {
        $this->flagManager = $flagManager;
        $this->changeFilter = $changeFilter;
    }

    /**
     * @param int $storeId
     * @return bool
     */
    public function isDone(int $storeId): bool
    {
        return $this->flagManager->getFlagData(self::FLAG_PREFIX . $storeId) === $this->changeFilter->hashVersion();
    }

    /**
     * One that stops half-way is not done, not even when an earlier one was
     *
     * @param int $storeId
     * @return void
     */
    public function started(int $storeId): void
    {
        $this->flagManager->deleteFlag(self::FLAG_PREFIX . $storeId);
    }

    /**
     * @param int $storeId
     * @return void
     */
    public function done(int $storeId): void
    {
        $this->flagManager->saveFlag(self::FLAG_PREFIX . $storeId, $this->changeFilter->hashVersion());
    }
}
