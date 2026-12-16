<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Cron;

use BradSearch\SearchGraphQl\Cron\SendCheckedProducts;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use BradSearch\SearchGraphQl\Model\Sync\FetchGate;
use BradSearch\SearchGraphQl\Model\Sync\WebhookNotifier;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class SendCheckedProductsTest extends TestCase
{
    /** @var CatalogCheckQueue&MockObject */
    private $queue;

    /** @var ChangeFilter&MockObject */
    private $filter;

    /** @var WebhookNotifier&MockObject */
    private $notifier;

    /** @var FetchGate&MockObject */
    private $gate;

    private bool $locked = false;

    protected function setUp(): void
    {
        $this->queue = $this->createMock(CatalogCheckQueue::class);
        $this->filter = $this->createMock(ChangeFilter::class);
        $this->notifier = $this->createMock(WebhookNotifier::class);
        // Store views 1 and 2 are one store in BradSearch, 3 is another.
        $this->notifier->method('destination')->willReturnCallback(static function (int $storeId): string {
            return $storeId === 3 ? 'b' : 'a';
        });
        $this->gate = $this->createMock(FetchGate::class);
    }

    public function testStoreViewsOfOneDestinationAreSentOnceAndStoredForEach(): void
    {
        $this->gate->method('isOpen')->willReturn(true);
        $this->queue->method('firstStore')->willReturnOnConsecutiveCalls(1, null);
        $this->queue->expects($this->once())->method('next')->with(1, [1, 2], 100)
            ->willReturn([1 => [10 => $this->mark('t1'), 11 => $this->mark('t2', true)], 2 => [10 => $this->mark('t3')]]);
        $this->filter->expects($this->once())->method('filter')
            ->with([1 => [10, 11], 2 => [10]], [1 => [11], 2 => []])
            ->willReturn([
                1 => ['changed' => [11], 'hashes' => [11 => 'x']],
                2 => ['changed' => [10], 'hashes' => [10 => 'y']],
            ]);
        $this->gate->expects($this->once())->method('close')->with([11, 10]);
        $this->notifier->expects($this->once())->method('notify')->with([11, 10], 1, 0, true)->willReturn(true);
        $stored = [];
        $this->filter->method('store')->willReturnCallback(static function (array $hashes, int $id) use (&$stored): void {
            $stored[$id] = $hashes;
        });
        $this->queue->expects($this->once())->method('remove')->with([1, 2], [10, 11], ['t1', 't2', 't3']);

        $this->send();

        $this->assertSame([1 => [11 => 'x'], 2 => [10 => 'y']], $stored);
    }

    public function testNothingIsSentWhileBradSearchReadsTheLastBatch(): void
    {
        $this->gate->method('isOpen')->willReturn(false);
        $this->queue->method('firstStore')->willReturn(1);
        $this->queue->expects($this->never())->method('next');
        $this->notifier->expects($this->never())->method('notify');

        $this->send();
    }

    public function testProductsRealTimeSyncHasSentSinceAreDroppedWithoutAPush(): void
    {
        $this->gate->method('isOpen')->willReturn(true);
        $this->queue->method('firstStore')->willReturnOnConsecutiveCalls(3, null);
        $this->queue->method('next')->willReturn([3 => [10 => $this->mark('t')]]);
        $this->filter->method('filter')->willReturn([3 => ['changed' => [], 'hashes' => []]]);
        $this->gate->expects($this->never())->method('close');
        $this->notifier->expects($this->never())->method('notify');
        $this->queue->expects($this->once())->method('remove')->with([3], [10], ['t']);

        $this->send(5);
    }

    public function testAFailedPushKeepsTheProductsAndStoresNoHash(): void
    {
        $this->gate->method('isOpen')->willReturn(true);
        $this->queue->method('firstStore')->willReturn(3);
        $this->queue->method('next')->willReturn([3 => [10 => $this->mark('t')]]);
        $this->filter->method('filter')->willReturn([3 => ['changed' => [10], 'hashes' => [10 => 'x']]]);
        $this->notifier->expects($this->once())->method('notify')->willReturn(false);
        $this->gate->expects($this->once())->method('close');
        $this->filter->expects($this->never())->method('store');
        $this->queue->expects($this->never())->method('remove');

        $this->send(5);
    }

    public function testABatchThatCannotBeComparedStaysQueued(): void
    {
        $this->gate->method('isOpen')->willReturn(true);
        $this->queue->method('firstStore')->willReturn(3);
        $this->queue->method('next')->willReturn([3 => [10 => $this->mark('t')]]);
        $this->filter->method('filter')->willThrowException(new \RuntimeException('deadlock'));
        $this->notifier->expects($this->never())->method('notify');
        $this->queue->expects($this->never())->method('remove');

        $this->send(5);
    }

    public function testOnlyOneRunSendsAtATime(): void
    {
        $this->locked = true;
        $this->queue->expects($this->never())->method('firstStore');

        $this->send(5);
    }

    /**
     * @return array{forced: bool, token: string}
     */
    private function mark(string $token, bool $forced = false): array
    {
        return ['forced' => $forced, 'token' => $token];
    }

    private function send(int $runSeconds = 0): void
    {
        $stores = $this->createMock(CatalogCheckStores::class);
        $stores->method('inMode')->with('send')->willReturn([1, 2, 3]);

        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn(!$this->locked);

        (new SendCheckedProducts(
            $stores,
            $this->queue,
            $this->filter,
            $this->notifier,
            $this->gate,
            $lock,
            new NullLogger(),
            $runSeconds
        ))->execute();
    }
}
