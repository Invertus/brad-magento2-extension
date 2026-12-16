<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Console\Command;

use BradSearch\SearchGraphQl\Cron\CheckCatalog;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use Magento\Framework\Lock\LockManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Run once after an update that changes what is hashed (a new attribute provider changes every product's
 * hash), right before a full sync. Without it the next check and the real-time sync send the whole catalog.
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
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @param CatalogCheckStores $stores
     * @param CatalogCheck $check
     * @param StoreWideSettings $settings
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        CatalogCheckStores $stores,
        CatalogCheck $check,
        StoreWideSettings $settings,
        LockManagerInterface $lockManager
    ) {
        $this->stores = $stores;
        $this->check = $check;
        $this->settings = $settings;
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
        if (!$this->lockManager->lock(CheckCatalog::LOCK, 0)) {
            $output->writeln('<error>The catalog check is running, try again later.</error>');
            return 1;
        }

        try {
            $failed = 0;
            $storeIds = $this->stores->syncEnabled();
            $settings = array_map([$this->settings, 'current'], array_combine($storeIds, $storeIds));
            foreach ($this->check->baseline($storeIds) as $storeId => $count) {
                $this->settings->remember($storeId, $settings[$storeId]);
                $failed += $count['failed'];
                $output->writeln(sprintf(
                    'Store view %d: %d products recorded, %d could not be read',
                    $storeId,
                    $count['checked'],
                    $count['failed']
                ));
            }
        } finally {
            $this->lockManager->unlock(CheckCatalog::LOCK);
        }
        $output->writeln('Now run a full sync in BradSearch: changes made before this were not sent.');

        return $failed === 0 ? 0 : 1;
    }
}
