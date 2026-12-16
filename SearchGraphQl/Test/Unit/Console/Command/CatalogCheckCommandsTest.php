<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Console\Command;

use BradSearch\SearchGraphQl\Console\Command\CatalogCheckAccept;
use BradSearch\SearchGraphQl\Console\Command\CatalogCheckBaseline;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckBaselines;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\RelatedFingerprints;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use BradSearch\SearchGraphQl\Test\Unit\Model\Sync\InMemoryFlags;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CatalogCheckCommandsTest extends TestCase
{
    use InMemoryFlags;

    /** @var CatalogCheckQueue&MockObject */
    private $queue;

    /** @var string[] Every step in order */
    private array $steps = [];

    private CatalogCheckNotices $notices;

    private bool $locked = true;

    protected function setUp(): void
    {
        $this->queue = $this->createMock(CatalogCheckQueue::class);
        $this->queue->method('clear')->willReturnCallback(function (int $storeId): int {
            $this->steps[] = "clear $storeId";
            return 7;
        });
        $this->notices = new CatalogCheckNotices($this->flagManager());
        $this->notices->replace(['baseline' => [1, 2], 'held' => [1]]);
    }

    public function testABaselineIsDoneForTheStoreViewsThatWereReadCompletely(): void
    {
        $output = $this->baseline([1 => 0, 2 => 3], 1);

        $this->assertSame(
            ['started 1', 'started 2', 'baseline', 'remember 1', 'clear 1', 'done 1', 'remember 2', 'unlock'],
            $this->steps
        );
        $this->assertSame(['baseline' => [2]], $this->notices->all());
        $this->assertStringContainsString('Not complete', $output);
        $this->assertStringNotContainsString('Now run a full sync', $output);
    }

    public function testACompleteBaselineAsksForAFullSync(): void
    {
        $output = $this->baseline([1 => 0, 2 => 0], 0);

        $this->assertStringContainsString('7 waiting products removed', $output);
        $this->assertStringContainsString('Now run a full sync', $output);
        $this->assertSame([], $this->notices->all());
    }

    public function testNeitherCommandRunsDuringACheck(): void
    {
        $this->locked = false;
        $this->queue->expects($this->never())->method('acceptDeletions');

        $this->baseline([1 => 0], 1);
        $this->accept(1);

        $this->assertSame([], $this->steps);
    }

    public function testAcceptReleasesDeletionsAndNames(): void
    {
        $this->queue->method('acceptDeletions')->willReturn(120);

        $output = $this->accept(0);

        $this->assertStringContainsString('120 deleted products', $output);
        $this->assertStringContainsString('5 deleted categories', $output);
        $this->assertStringContainsString('BradSearch may hold', $output);
        $this->assertSame(['baseline' => [1, 2]], $this->notices->all());
        $this->assertSame(['unlock'], $this->steps);
    }

    /**
     * @param array<int, int> $failed store id => products that could not be read
     */
    private function baseline(array $failed, int $exitCode): string
    {
        $stores = $this->createMock(CatalogCheckStores::class);
        $stores->method('syncEnabled')->willReturn(array_keys($failed));
        $check = $this->createMock(CatalogCheck::class);
        $check->method('baseline')->willReturnCallback(function () use ($failed): array {
            $this->steps[] = 'baseline';
            return array_map(static function (int $count): array {
                return ['checked' => 10, 'failed' => $count];
            }, $failed);
        });
        $settings = $this->createMock(StoreWideSettings::class);
        $settings->method('current')->willReturn(['tax' => 'x']);
        $settings->method('remember')->willReturnCallback(function (int $storeId): void {
            $this->steps[] = "remember $storeId";
        });
        $baselines = $this->createMock(CatalogCheckBaselines::class);
        foreach (['started', 'done'] as $method) {
            $baselines->method($method)->willReturnCallback(function (int $storeId) use ($method): void {
                $this->steps[] = "$method $storeId";
            });
        }

        return $this->execute(new CatalogCheckBaseline(
            $stores,
            $check,
            $settings,
            $baselines,
            $this->queue,
            $this->notices,
            $this->lock()
        ), $exitCode);
    }

    private function accept(int $exitCode): string
    {
        $fingerprints = $this->createMock(RelatedFingerprints::class);
        $fingerprints->method('accept')->willReturn(5);

        return $this->execute(
            new CatalogCheckAccept($this->queue, $fingerprints, $this->notices, $this->lock()),
            $exitCode
        );
    }

    private function lock(): LockManagerInterface
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn($this->locked);
        $lock->method('unlock')->willReturnCallback(function (): bool {
            $this->steps[] = 'unlock';
            return true;
        });

        return $lock;
    }

    private function execute(Command $command, int $exitCode): string
    {
        $tester = new CommandTester($command);
        $this->assertSame($exitCode, $tester->execute([]));

        return $tester->getDisplay();
    }
}
