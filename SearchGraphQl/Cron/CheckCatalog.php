<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Cron;

use BradSearch\SearchGraphQl\Model\Config\Source\CatalogCheckMode;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Nightly: finds what real-time sync missed. SendCheckedProducts sends it.
 */
class CheckCatalog
{
    public const LOCK = 'bradsearch_catalog_check';

    /**
     * @var CatalogCheckStores
     */
    private CatalogCheckStores $stores;

    /**
     * @var CatalogCheck
     */
    private CatalogCheck $check;

    /**
     * @var StoreWideSettings
     */
    private StoreWideSettings $settings;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param CatalogCheckStores $stores
     * @param CatalogCheck $check
     * @param StoreWideSettings $settings
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        CatalogCheckStores $stores,
        CatalogCheck $check,
        StoreWideSettings $settings,
        LockManagerInterface $lockManager,
        LoggerInterface $logger
    ) {
        $this->stores = $stores;
        $this->check = $check;
        $this->settings = $settings;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $send = $this->stores->inMode(CatalogCheckMode::SEND);
        $storeIds = array_merge($send, $this->stores->inMode(CatalogCheckMode::REPORT));
        if (empty($storeIds)) {
            return;
        }
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            $this->logger->warning('BradSearch Catalog check: The last check is still running, skipping this one');
            return;
        }

        try {
            $this->run($storeIds, $send);
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch Catalog check: Failed', ['error' => $e->getMessage()]);
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * @param int[] $storeIds
     * @param int[] $send
     * @return void
     */
    private function run(array $storeIds, array $send): void
    {
        $start = microtime(true);
        $current = [];
        $changed = [];
        foreach ($storeIds as $storeId) {
            $current[$storeId] = $this->settings->current($storeId);
            $changed[$storeId] = $this->settings->changed($storeId, $current[$storeId]);
            $this->settings->rememberNew($storeId, $current[$storeId]);
        }
        $forced = array_values(array_filter($send, static function (int $storeId) use ($changed): bool {
            return !empty($changed[$storeId]);
        }));

        $counts = $this->check->check($storeIds, $send, $forced);

        $seconds = (int)round(microtime(true) - $start);
        foreach ($counts as $storeId => $count) {
            // Products of a failed group were not queued, so the next check must see the change again.
            if (in_array($storeId, $forced, true) && $count['failed'] === 0) {
                $this->settings->remember($storeId, $current[$storeId]);
            }
            $this->logger->info('BradSearch Catalog check: Finished', [
                'store_id' => $storeId,
                'mode' => in_array($storeId, $send, true) ? CatalogCheckMode::SEND : CatalogCheckMode::REPORT,
            ] + $count + ['settings_changed' => $changed[$storeId], 'seconds' => $seconds]);
        }
    }
}
