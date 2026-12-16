<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Console\Command;

use BradSearch\SearchGraphQl\Cron\CheckCatalog;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\RelatedFingerprints;
use Magento\Framework\Lock\LockManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Says that what the catalog check holds back as gone really was deleted.
 */
class CatalogCheckAccept extends Command
{
    /**
     * @var CatalogCheckQueue
     */
    private CatalogCheckQueue $queue;

    /**
     * @var RelatedFingerprints
     */
    private RelatedFingerprints $fingerprints;

    /**
     * @var CatalogCheckNotices
     */
    private CatalogCheckNotices $notices;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @param CatalogCheckQueue $queue
     * @param RelatedFingerprints $fingerprints
     * @param CatalogCheckNotices $notices
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        CatalogCheckQueue $queue,
        RelatedFingerprints $fingerprints,
        CatalogCheckNotices $notices,
        LockManagerInterface $lockManager
    ) {
        $this->queue = $queue;
        $this->fingerprints = $fingerprints;
        $this->notices = $notices;
        $this->lockManager = $lockManager;
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('bradsearch:catalog-check:accept')
            ->setDescription('Accept the deletions the nightly catalog check holds back, so they are sent.');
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
            $products = $this->queue->acceptDeletions();
            $names = $this->fingerprints->accept();
            $this->notices->settle(CatalogCheckNotices::HELD);
        } finally {
            $this->lockManager->unlock(CheckCatalog::LOCK);
        }
        $output->writeln(sprintf('%d deleted products will be sent in the next minutes.', $products));
        $output->writeln(sprintf(
            'Products of %d deleted categories, options and attributes will be sent after the next check.',
            $names
        ));
        $output->writeln('BradSearch may hold many deletions at once too, until they are approved there.');

        return 0;
    }
}
