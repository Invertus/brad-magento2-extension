<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Console\Command;

use BradSearch\SearchGraphQl\Cron\CheckCatalog;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckBaselines;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use Magento\Framework\Lock\LockManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Run before the catalog check may send, and again after an update that changes what is hashed (a new attribute
 * provider changes every product's hash), each time right before a full sync.
 */
class CatalogCheckBaseline extends Command
{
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
     * @var CatalogCheckBaselines
     */
    private CatalogCheckBaselines $baselines;

    /**
     * @var CatalogCheckQueue
     */
    private CatalogCheckQueue $queue;

    /**
     * @var CatalogCheckNotices
     */
    private CatalogCheckNotices $notices;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @param CatalogCheckStores $stores
     * @param CatalogCheck $check
     * @param StoreWideSettings $settings
     * @param CatalogCheckBaselines $baselines
     * @param CatalogCheckQueue $queue
     * @param CatalogCheckNotices $notices
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        CatalogCheckStores $stores,
        CatalogCheck $check,
        StoreWideSettings $settings,
        CatalogCheckBaselines $baselines,
        CatalogCheckQueue $queue,
        CatalogCheckNotices $notices,
        LockManagerInterface $lockManager
    ) {
        $this->stores = $stores;
        $this->check = $check;
        $this->settings = $settings;
        $this->baselines = $baselines;
        $this->queue = $queue;
        $this->notices = $notices;
        $this->lockManager = $lockManager;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('bradsearch:catalog-check:baseline')
            ->setDescription('Record the catalog as already sent to BradSearch. Run a full sync right after it.');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeIds = $this->stores->syncEnabled();
        if (empty($storeIds)) {
            $output->writeln('<error>No store view has real-time sync on, so nothing was recorded.</error>');
            return 1;
        }
        if (!$this->lockManager->lock(CheckCatalog::LOCK, 0)) {
            $output->writeln('<error>The catalog check is running, try again later.</error>');
            return 1;
        }

        try {
            $complete = true;
            array_map([$this->baselines, 'started'], $storeIds);
            $settings = array_map([$this->settings, 'current'], array_combine($storeIds, $storeIds));
            foreach ($this->check->baseline($storeIds) as $storeId => $count) {
                $this->settings->remember($storeId, $settings[$storeId]);
                $output->writeln(sprintf(
                    'Store view %d: %d products recorded, %d could not be read',
                    $storeId,
                    $count['checked'],
                    $count['failed']
                ));
                if (in_array(null, $settings[$storeId], true)) {
                    $output->writeln(sprintf('Store view %d: its store-wide settings could not be read', $storeId));
                    $complete = false;
                } elseif ($count['failed'] > 0) {
                    $complete = false;
                } else {
                    // The full sync brings what was still waiting to be sent.
                    $output->writeln(sprintf(
                        'Store view %d: %d waiting products removed, the full sync covers them',
                        $storeId,
                        $this->queue->clear($storeId)
                    ));
                    $this->baselines->done($storeId);
                    $this->notices->settle(CatalogCheckNotices::BASELINE, [$storeId]);
                    $this->notices->settle(CatalogCheckNotices::HELD, [$storeId]);
                }
            }
        } finally {
            $this->lockManager->unlock(CheckCatalog::LOCK);
        }
        if (!$complete) {
            $output->writeln('<error>Not complete, see var/log/bradsearch.log. Run it again.</error>');
            return 1;
        }
        $output->writeln('<comment>Now run a full sync in BradSearch: changes made before this were not sent.</comment>');

        return 0;
    }
}
