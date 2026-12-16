<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Cron;

use BradSearch\SearchGraphQl\Cron\CheckCatalog;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CheckCatalogTest extends TestCase
{
    private const COUNT = ['checked' => 5, 'different' => 1, 'no_stored_hash' => 0, 'deleted' => 0, 'failed' => 0];

    /** @var CatalogCheck&MockObject */
    private $check;

    /** @var StoreWideSettings&MockObject */
    private $settings;

    /** @var LockManagerInterface&MockObject */
    private $lock;

    protected function setUp(): void
    {
        $this->check = $this->createMock(CatalogCheck::class);
        $this->settings = $this->createMock(StoreWideSettings::class);
        $this->settings->method('current')->willReturn(['tax' => 'new']);
        $this->lock = $this->createMock(LockManagerInterface::class);
    }

    public function testDoesNothingWhenNoStoreViewUsesTheCheck(): void
    {
        $this->lock->expects($this->never())->method('lock');
        $this->check->expects($this->never())->method('check');

        $this->cron([], []);
    }

    public function testSkipsWhileAnotherCheckRuns(): void
    {
        $this->lock->method('lock')->willReturn(false);
        $this->lock->expects($this->never())->method('unlock');
        $this->check->expects($this->never())->method('check');

        $this->cron([1], []);
    }

    public function testAChangedSettingIsSentAndRememberedOnlyWhereTheStoreViewSends(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->settings->method('changed')->willReturn(['tax']);
        $this->check->expects($this->once())->method('check')->with([1, 2], [1], [1])
            ->willReturn([1 => self::COUNT, 2 => self::COUNT]);
        $this->settings->expects($this->once())->method('remember')->with(1, ['tax' => 'new']);
        $this->lock->expects($this->once())->method('unlock');

        $this->cron([1], [2]);
    }

    public function testAChangedSettingIsNotRememberedWhenAGroupFailed(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->settings->method('changed')->willReturn(['tax']);
        $this->check->method('check')->willReturn([1 => ['failed' => 3] + self::COUNT]);
        $this->settings->expects($this->never())->method('remember');

        $this->cron([1], []);
    }

    public function testAFailureReleasesTheLockAndIsNotThrown(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->check->method('check')->willThrowException(new \RuntimeException('gone away'));
        $this->lock->expects($this->once())->method('unlock');

        $this->cron([1], []);
    }

    /**
     * @param int[] $send
     * @param int[] $report
     */
    private function cron(array $send, array $report): void
    {
        $stores = $this->createMock(CatalogCheckStores::class);
        $stores->method('inMode')->willReturnMap([['send', $send], ['report', $report]]);

        (new CheckCatalog($stores, $this->check, $this->settings, $this->lock, new NullLogger()))->execute();
    }
}
