<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Cron;

use BradSearch\SearchGraphQl\Cron\CheckCatalog;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use BradSearch\SearchGraphQl\Test\Unit\Model\Sync\InMemoryFlags;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CheckCatalogTest extends TestCase
{
    use InMemoryFlags;

    private const COUNT = [
        'checked' => 5, 'different' => 1, 'no_stored_hash' => 0, 'deleted' => 0,
        'deletions_held' => 0, 'names_held' => 0, 'failed' => 0,
    ];

    /** @var CatalogCheck&MockObject */
    private $check;

    /** @var StoreWideSettings&MockObject */
    private $settings;

    /** @var LockManagerInterface&MockObject */
    private $lock;

    private CatalogCheckNotices $notices;

    /** @var int|null Store view one of whose settings providers fails */
    private ?int $settingsFail = null;

    protected function setUp(): void
    {
        $this->check = $this->createMock(CatalogCheck::class);
        $this->settings = $this->createMock(StoreWideSettings::class);
        $this->settings->method('current')->willReturnCallback(function (int $storeId): array {
            return ['tax' => 'new'] + ($storeId === $this->settingsFail ? ['prices' => null] : []);
        });
        $this->lock = $this->createMock(LockManagerInterface::class);
        $this->notices = new CatalogCheckNotices($this->flagManager());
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

    public function testAStoreViewWhoseSettingsCannotBeReadIsStillCheckedAndSaysSo(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->settingsFail = 1;
        $this->check->expects($this->once())->method('check')->with([1, 2], [1, 2], [])
            ->willReturn([1 => self::COUNT, 2 => self::COUNT]);

        $this->cron([1, 2], []);

        $this->assertSame(['failed' => [1]], $this->notices->all());
    }

    public function testTheMessageGoesAwayWhenTheCheckIsSwitchedOff(): void
    {
        $this->notices->replace(['held' => [1], 'baseline' => [2]]);

        $this->cron([], []);

        $this->assertSame([], $this->notices->all());
    }

    public function testAChangedSettingIsRememberedThoughAGroupFailedBecauseItsRangeIsKept(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->settings->method('changed')->willReturn(['tax']);
        $this->check->method('check')->willReturn([1 => ['failed' => 3] + self::COUNT]);
        $this->settings->expects($this->once())->method('remember');

        $this->cron([1], []);

        $this->assertSame(['failed' => [1]], $this->notices->all());
    }

    public function testAStoreViewWithoutABaselineOnlyReportsAndAsksForOne(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->check->expects($this->once())->method('check')->with([1, 2], [2], [])
            ->willReturn([1 => self::COUNT, 2 => self::COUNT]);

        $this->cron([1, 2], [], [2]);

        $this->assertSame(['baseline' => [1]], $this->notices->all());
    }

    public function testWhatIsHeldIsShownUntilACheckFindsNothingHeld(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->check->method('check')->willReturnOnConsecutiveCalls(
            [1 => ['deletions_held' => 200] + self::COUNT, 2 => ['names_held' => 1] + self::COUNT],
            [1 => self::COUNT, 2 => self::COUNT]
        );

        $this->cron([1, 2], []);
        $this->assertSame(['held' => [1, 2]], $this->notices->all());
        $this->cron([1, 2], []);
        $this->assertSame([], $this->notices->all());
    }

    public function testAFailureReleasesTheLockAndIsNotThrown(): void
    {
        $this->lock->method('lock')->willReturn(true);
        $this->check->method('check')->willThrowException(new \RuntimeException('gone away'));
        $this->lock->expects($this->once())->method('unlock');

        $this->cron([1], []);

        $this->assertSame(['failed' => [1]], $this->notices->all());
    }

    /**
     * @param int[] $send
     * @param int[] $report
     * @param int[]|null $sending Of $send, the ones with a baseline; null for all
     */
    private function cron(array $send, array $report, ?array $sending = null): void
    {
        $stores = $this->createMock(CatalogCheckStores::class);
        $stores->method('inMode')->willReturnMap([['send', $send], ['report', $report]]);
        $stores->method('sending')->willReturn($sending ?? $send);

        (new CheckCatalog(
            $stores,
            $this->check,
            $this->settings,
            $this->notices,
            $this->lock,
            new NullLogger()
        ))->execute();
    }
}
