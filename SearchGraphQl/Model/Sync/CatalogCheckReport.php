<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\File\WriteInterface;
use Psr\Log\LoggerInterface;

/**
 * Every product the last catalog check found, in var/log/bradsearch_catalog_check.csv, to compare with what a
 * full sync finds. Written anew by each check, with the one before kept beside it: in report mode the same
 * products are found every night, and in the log they would add up.
 */
class CatalogCheckReport
{
    public const FILE = 'bradsearch_catalog_check.csv';
    public const PREVIOUS_FILE = 'bradsearch_catalog_check.previous.csv';

    /**
     * @var Filesystem
     */
    private Filesystem $filesystem;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var WriteInterface|null
     */
    private ?WriteInterface $file = null;

    /**
     * @param Filesystem $filesystem
     * @param LoggerInterface $logger
     */
    public function __construct(Filesystem $filesystem, LoggerInterface $logger)
    {
        $this->filesystem = $filesystem;
        $this->logger = $logger;
    }

    /**
     * @return void
     */
    public function start(): void
    {
        $this->file = null;
        try {
            $directory = $this->filesystem->getDirectoryWrite(DirectoryList::LOG);
            if ($directory->isExist(self::FILE)) {
                $directory->renameFile(self::FILE, self::PREVIOUS_FILE);
            }
            $this->file = $directory->openFile(self::FILE, 'w');
            $this->file->write("store_id,reason,product_id\n");
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * @param int $storeId
     * @param string $reason
     * @param int[] $productIds
     * @return void
     */
    public function add(int $storeId, string $reason, array $productIds): void
    {
        if ($this->file === null || empty($productIds)) {
            return;
        }

        try {
            $this->file->write("$storeId,$reason," . implode("\n$storeId,$reason,", $productIds) . "\n");
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * @return void
     */
    public function finish(): void
    {
        if ($this->file !== null) {
            $this->file->close();
            $this->file = null;
        }
    }

    /**
     * The check itself does not depend on the file
     *
     * @param \Throwable $e
     * @return void
     */
    private function failed(\Throwable $e): void
    {
        $this->file = null;
        $this->logger->error('BradSearch Catalog check: Could not write the product list', [
            'file' => self::FILE,
            'error' => $e->getMessage()
        ]);
    }
}
