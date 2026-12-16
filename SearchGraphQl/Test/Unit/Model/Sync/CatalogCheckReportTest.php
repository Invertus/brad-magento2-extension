<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckReport;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filesystem\File\WriteInterface as FileWriteInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class CatalogCheckReportTest extends TestCase
{
    public function testEveryProductIsALineAndThePreviousListIsKept(): void
    {
        $content = '';
        $file = $this->createMock(FileWriteInterface::class);
        $file->method('write')->willReturnCallback(static function (string $data) use (&$content): int {
            $content .= $data;
            return strlen($data);
        });
        $directory = $this->createMock(WriteInterface::class);
        $directory->method('isExist')->willReturn(true);
        $directory->expects($this->once())->method('renameFile')
            ->with('bradsearch_catalog_check.csv', 'bradsearch_catalog_check.previous.csv');
        $directory->method('openFile')->with('bradsearch_catalog_check.csv', 'w')->willReturn($file);

        $report = $this->report($directory, new NullLogger());
        $report->start();
        $report->add(1, 'different', [10, 20]);
        $report->add(1, 'related', []);
        $report->add(2, 'deleted', [30]);
        $report->finish();

        $this->assertSame("store_id,reason,product_id\n1,different,10\n1,different,20\n2,deleted,30\n", $content);
    }

    public function testAFullDiskDoesNotStopTheCheck(): void
    {
        $file = $this->createMock(FileWriteInterface::class);
        $file->method('write')->willThrowException(new \RuntimeException('No space left on device'));
        $directory = $this->createMock(WriteInterface::class);
        $directory->method('openFile')->willReturn($file);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $report = $this->report($directory, $logger);
        $report->start();
        $report->add(1, 'different', [10]);
        $report->finish();
    }

    private function report(WriteInterface $directory, LoggerInterface $logger): CatalogCheckReport
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        return new CatalogCheckReport($filesystem, $logger);
    }
}
