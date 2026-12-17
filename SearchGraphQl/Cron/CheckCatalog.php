<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Cron;

use BradSearch\SearchGraphQl\Model\Config\Source\CatalogCheckMode;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckReport;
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
     * @var CatalogCheckNotices
     */
    private CatalogCheckNotices $notices;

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
     * @param CatalogCheckNotices $notices
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        CatalogCheckStores $stores,
        CatalogCheck $check,
        StoreWideSettings $settings,
        CatalogCheckNotices $notices,
        LockManagerInterface $lockManager,
        LoggerInterface $logger
    ) {
        $this->stores = $stores;
        $this->check = $check;
        $this->settings = $settings;
        $this->notices = $notices;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $storeIds = array_merge(
            $this->stores->inMode(CatalogCheckMode::SEND),
            $this->stores->inMode(CatalogCheckMode::REPORT)
        );
        if (empty($storeIds)) {
            $this->notices->replace([]);
            return;
        }
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            $this->logger->warning('BradSearch Catalog check: The last check is still running, skipping this one');
            return;
        }

        try {
            $this->run($storeIds, $this->stores->sending());
        } catch (\Throwable $e) {
            $this->logger->error('BradSearch Catalog check: Failed', ['error' => $e->getMessage()]);
            $this->notices->replace([CatalogCheckNotices::FAILED => $storeIds] + $this->notices->all());
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * @param int[] $storeIds
     * @param int[] $send Of them, the ones that send
     * @return void
     */
    private function run(array $storeIds, array $send): void
    {
        $start = microtime(true);
        $noBaseline = array_values(array_diff($this->stores->inMode(CatalogCheckMode::SEND), $send));
        if (!empty($noBaseline)) {
            $this->logger->error(
                'BradSearch Catalog check: Only reporting for these store views, nothing is sent: run '
                . 'bradsearch:catalog-check:baseline, then a full sync',
                ['store_ids' => $noBaseline]
            );
        }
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
        $held = [];
        $failed = [];
        foreach ($counts as $storeId => $count) {
            // Products that could not be checked are in the failed ranges, the next check sends them.
            if (in_array($storeId, $forced, true)) {
                $this->settings->remember($storeId, $current[$storeId]);
            }
            if ($count['deletions_held'] + $count['names_held'] > 0) {
                $held[] = $storeId;
            }
            if ($count['failed'] > 0 || in_array(null, $current[$storeId], true)) {
                $failed[] = $storeId;
            }
            $this->logger->info('BradSearch Catalog check: Finished', [
                'store_id' => $storeId,
                'mode' => in_array($storeId, $send, true) ? CatalogCheckMode::SEND : CatalogCheckMode::REPORT,
            ] + $count + [
                'settings_changed' => $changed[$storeId],
                'products_in' => CatalogCheckReport::FILE,
                'seconds' => $seconds,
            ]);
        }
        $this->notices->replace([
            CatalogCheckNotices::BASELINE => $noBaseline,
            CatalogCheckNotices::HELD => $held,
            CatalogCheckNotices::FAILED => $failed,
        ]);
    }
}
