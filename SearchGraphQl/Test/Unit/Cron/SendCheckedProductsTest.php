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
use BradSearch\SearchGraphQl\Model\Sync\ProductRelations;
use BradSearch\SearchGraphQl\Model\Sync\SendOrder;
use BradSearch\SearchGraphQl\Model\Sync\WebhookNotifier;
use BradSearch\SearchGraphQl\Test\Unit\Model\Sync\InMemoryFlags;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * With the real gate and order: what they decide together is what the job does.
 */
class SendCheckedProductsTest extends TestCase
{
    use InMemoryFlags;

    /** @var ChangeFilter&MockObject */
    private $filter;

    /** @var WebhookNotifier&MockObject */
    private $notifier;

    /** @var LockManagerInterface&MockObject */
    private $lock;

    private FetchGate $gate;

    /** @var array<int, array<int, array{forced: bool, deleted: bool, token: string}>> store id => product id => its mark */
    private array $queued = [];

    /** @var array<int, int[]> child id => parent ids */
    private array $parents = [];

    /** @var array<int, int[]> store id => changed ids where nothing moved that a parent uses */
    private array $unmoved = [];

    /** @var string[] Every step in order */
    private array $steps = [];

    /** @var callable(int): bool What BradSearch answers, by store id */
    private $answer;

    private bool $refused = false;

    private ?int $rateLimitWait = null;

    private bool $read = true;

    /** @var int[]|null Store views BradSearch reads a batch for, null for all */
    private ?array $readers = null;

    private SendOrder $order;

    protected function setUp(): void
    {
        $this->gate = new FetchGate($this->flagManager());
        $this->order = new SendOrder($this->flagManager());
        $this->answer = static function (): bool {
            return true;
        };
        $this->filter = $this->createMock(ChangeFilter::class);
        $this->filter->method('claim')->willReturnCallback(function (array $stored, array $hashes, int $storeId): string {
            $this->assertSame(array_keys($stored), array_keys($hashes));
            $this->steps[] = "claim $storeId " . implode(',', array_keys($stored));
            return "claim of $storeId";
        });
        $this->filter->method('store')->willReturnCallback(
            function (array $hashes, int $storeId, string $claim): void {
                $this->assertSame("claim of $storeId", $claim);
                $this->steps[] = "store $storeId " . implode(',', array_keys($hashes));
            }
        );
        $this->notifier = $this->createMock(WebhookNotifier::class);
        // Store views 1 and 2 are one store in BradSearch, 3 is another.
        $this->notifier->method('destination')->willReturnCallback(static function (int $storeId): string {
            return $storeId === 3 ? 'b' : 'a';
        });
        $this->notifier->method('notify')->willReturnCallback(function (array $ids, int $storeId, int $version, bool $changesOnly): bool {
            $this->assertTrue($changesOnly, 'or BradSearch drops ids it was sent a minute ago');
            $this->assertFalse($this->gate->isOpen(time()), 'BradSearch can start reading before the push returns');
            $this->steps[] = "push $storeId " . implode(',', $ids);
            if ($this->read) {
                foreach ($this->readers ?? [1, 2, 3] as $reader) {
                    $this->gate->noteRead($reader, $ids, time());
                }
            }
            return ($this->answer)($storeId);
        });
        $this->notifier->method('wasRefused')->willReturnCallback(function (): bool {
            return $this->refused;
        });
        $this->notifier->method('rateLimitWait')->willReturnCallback(function (): ?int {
            return $this->rateLimitWait;
        });
        $this->lock = $this->createMock(LockManagerInterface::class);
    }

    public function testStoreViewsOfOneDestinationAreSentOnceAndStoredForEach(): void
    {
        $this->queued = [1 => [10 => $this->mark('t1'), 11 => $this->mark('t2', true)], 2 => [10 => $this->mark('t3')]];
        $this->filter->expects($this->once())->method('filter')
            ->with([1 => [10, 11], 2 => [10]], [1 => [11], 2 => []])
            ->willReturn([1 => $this->changed([11]), 2 => $this->changed([10])]);

        $this->send();

        $this->assertSame(
            ['claim 1 11', 'claim 2 10', 'push 1 11,10', 'store 1 11', 'store 2 10'],
            $this->steps
        );
        $this->assertSame([], $this->queued);
    }

    public function testTheParentOfAProductIsQueuedBeforeTheProductIsClaimedWhenItUsesWhatMoved(): void
    {
        $this->queued = [3 => [10 => $this->mark('t'), 11 => $this->mark('t'), 12 => $this->mark('t', true)]];
        $this->parents = [10 => [90, 11], 12 => [91]];
        $this->unmoved = [3 => [12]];
        $this->everythingIsChanged();
        $this->answer = static function (): bool {
            return false;
        };

        $this->send();

        $this->assertSame(['queue 3 90 forced', 'claim 3 10,11,12', 'push 3 10,11,12'], $this->steps);
        $this->assertArrayHasKey(90, $this->queued[3]);
        $this->assertArrayNotHasKey(91, $this->queued[3]);
    }

    public function testNothingIsSentWhileBradSearchReadsTheLastBatch(): void
    {
        $this->gate->close([1], [], [3], time());
        $this->queued = [3 => [10 => $this->mark('t')]];

        $this->send();

        $this->assertSame([], $this->steps);
        $this->assertNotSame([], $this->queued);
    }

    public function testNothingIsSentWhileAFullSyncRuns(): void
    {
        $this->gate->noteFullSyncPage(time());
        $this->queued = [3 => [10 => $this->mark('t')]];

        $this->send();

        $this->assertSame([], $this->steps);
        $this->assertNotSame([], $this->queued);
    }

    public function testProductsRealTimeSyncHasSentSinceAreDroppedWithoutAPush(): void
    {
        $this->queued = [3 => [10 => $this->mark('t')]];
        $this->filter->method('filter')->willReturn([3 => $this->changed([])]);

        $this->send();

        $this->assertSame([], $this->steps);
        $this->assertSame([], $this->queued);
        $this->assertTrue($this->gate->isOpen(time()));
    }

    public function testAFailedPushKeepsTheProductsAndStoresNoHash(): void
    {
        $this->queued = [3 => [10 => $this->mark('t')]];
        $this->everythingIsChanged();
        $this->read = false;
        $this->answer = static function (): bool {
            return false;
        };

        $this->send(5);

        $this->assertSame(['claim 3 10', 'push 3 10'], $this->steps);
        $this->assertNotSame([], $this->queued);
        // It may have timed out with BradSearch reading all the same.
        $this->assertFalse($this->gate->isOpen(time()));
    }

    public function testARefusedPushLeavesTheGateOpenAndTheNextStoreGoesOn(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')], 3 => [10 => $this->mark('t')]];
        $this->everythingIsChanged();
        $this->read = false;
        $this->refused = true;
        $this->answer = static function (int $storeId): bool {
            return $storeId === 3;
        };

        $this->send(5);

        $this->assertSame(['claim 1 10', 'push 1 10', 'claim 3 10', 'push 3 10', 'store 3 10'], $this->steps);
        $this->assertSame([1], array_keys($this->queued));
    }

    /**
     * Not the rest after a failure, which is ten minutes and longer each time
     */
    public function testAStoreBradSearchAsksToWaitWaitsAsLongAsItSaysAndKeepsItsProducts(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')]];
        $this->everythingIsChanged();
        $this->read = false;
        $this->refused = true;
        $this->rateLimitWait = 30;
        $this->answer = static function (): bool {
            return false;
        };

        $this->send();

        $this->assertSame([1], array_keys($this->queued));
        $this->assertTrue($this->gate->isOpen(time()));
        $this->assertTrue($this->order->isResting('a', time() + 28));
        $this->assertFalse($this->order->isResting('a', time() + 31));
    }

    public function testAWaitBradSearchAsksForIsAtMostTenMinutes(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')]];
        $this->everythingIsChanged();
        $this->refused = true;
        $this->rateLimitWait = 86400;
        $this->answer = static function (): bool {
            return false;
        };

        $this->send();

        $this->assertTrue($this->order->isResting('a', time() + 590));
        $this->assertFalse($this->order->isResting('a', time() + 601));
    }

    /**
     * BradSearch reads a batch back within seconds on a small shop; pushed as fast, the catalog check would use up
     * what BradSearch takes from a store in a minute and real-time pushes would be refused.
     */
    public function testAStoreIsPushedAgainOnlyAfter12Seconds(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')], 3 => [10 => $this->mark('t')]];
        $this->everythingIsChanged();
        $this->order->pushed('a', time());

        $this->send(2);

        $this->assertSame(['claim 3 10', 'push 3 10', 'store 3 10'], $this->steps);
        $this->assertFalse($this->order->mayPush('b', time()), 'a push is noted');

        $this->order->pushed('a', time() - 12);
        $this->send();

        $this->assertSame('push 1 10', $this->steps[4]);
    }

    /**
     * Not the end of the run: the minute is not lost
     */
    public function testARunWaitsForAStorePushedSecondsAgo(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')]];
        $this->everythingIsChanged();
        $this->order->pushed('a', time() - 11);

        $this->send(3);

        $this->assertSame(['claim 1 10', 'push 1 10', 'store 1 10'], $this->steps);
    }

    /**
     * What the notifier says of a push refused for coming too often is of the last push: here there was none
     */
    public function testABatchThatFailsBeforeItsPushRestsAsAFailure(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')]];
        $this->rateLimitWait = 30;
        $this->filter->method('filter')->willThrowException(new \RuntimeException('deadlock'));

        $this->send();

        $this->assertTrue($this->order->isResting('a', time() + 100));
    }

    public function testABatchThatCannotBeComparedStaysQueuedAndTheNextStoreGoesOn(): void
    {
        $this->queued = [1 => [10 => $this->mark('t')], 3 => [10 => $this->mark('t')]];
        // Twice: the failed one waits for its retry.
        $this->filter->expects($this->exactly(2))->method('filter')->willReturnCallback(function (array $ids): array {
            if (isset($ids[1])) {
                throw new \RuntimeException('deadlock');
            }
            return array_map([$this, 'changed'], $ids);
        });

        $this->send(5);

        $this->assertSame(['claim 3 10', 'push 3 10', 'store 3 10'], $this->steps);
        $this->assertSame([1], array_keys($this->queued));
    }

    public function testARunStopsWhenItsTimeIsUpThoughMoreIsWaiting(): void
    {
        $this->everythingIsChanged();
        $this->queued = [1 => [10 => $this->mark('t')], 3 => [10 => $this->mark('t')]];

        $this->send(0);

        $this->assertSame(['claim 1 10', 'push 1 10', 'store 1 10'], $this->steps);
    }

    /**
     * Without it the first store view and its first products would go again and again.
     */
    public function testATurnIsRecordedAlsoWhenThePushFails(): void
    {
        $this->everythingIsChanged();
        $this->answer = static function (): bool {
            return false;
        };
        $this->queued = [1 => [10 => $this->mark('t'), 25 => $this->mark('t')]];

        $this->send();

        $this->assertSame(25, $this->order->after(1));
        $this->assertSame(2, $this->order->next([1 => 'c', 2 => 'd'], time()));
    }

    /**
     * The next minute's run takes over; one that went on for long would hide a killed process for as long.
     */
    public function testARunEndsWithinItsMinute(): void
    {
        $seconds = (new \ReflectionClass(SendCheckedProducts::class))->getConstant('RUN_SECONDS');

        $this->assertLessThan(60, $seconds);
    }

    public function testTheLockIsReleased(): void
    {
        $this->lock->expects($this->once())->method('unlock');

        $this->send();
    }

    public function testOnlyOneRunSendsAtATime(): void
    {
        $this->queued = [3 => [10 => $this->mark('t')]];
        $this->lock->expects($this->never())->method('unlock');

        $this->send(5, false);

        $this->assertSame([], $this->steps);
    }

    /**
     * Its push was accepted, so the hashes were stored: without this nothing would ever send the products again.
     */
    public function testWhatWasNotReadInTimeIsForgottenAndSentAgainAfterARest(): void
    {
        $this->everythingIsChanged();
        $this->filter->method('forget')->willReturnCallback(function (array $ids, int $storeId): void {
            $this->steps[] = "forget $storeId " . implode(',', $ids);
        });
        $this->gate->close([10, 11, 12], [12], [3], time() - 1800);
        $this->gate->noteRead(3, [10], time() - 1700);

        $this->send(5);

        $this->assertSame(['queue 3 11 forced', 'queue 3 12 deleted', 'forget 3 11,12'], $this->steps);
        $this->assertTrue($this->order->isResting('3', time()));
        $this->assertFalse($this->order->isResting('3', time() + 600));

        // Once its turn comes and BradSearch reads it, it counts as working again.
        $this->steps = [];
        $this->flags['bradsearch_catalog_check_order']['failed']['3']['until'] = time();
        $this->send(5);
        $this->assertSame(['claim 3 11,12', 'push 3 11,12', 'store 3 11,12'], $this->steps);
        $this->send(5);
        $this->assertArrayNotHasKey('3', $this->flags['bradsearch_catalog_check_order']['failed']);
    }

    /**
     * Each of its batches took the whole half hour before, for every store view.
     */
    public function testAStoreViewBradSearchNeverReadsIsNotWaitedForWhileItRests(): void
    {
        $this->everythingIsChanged();
        $this->gate->close([7], [], [1, 2], time() - 1800);
        $this->gate->noteRead(1, [7], time() - 1700);
        $this->readers = [1];
        $this->queued = [1 => [10 => $this->mark('t')], 2 => [10 => $this->mark('t')]];

        $this->send(5);

        $this->assertSame(['queue 2 7 forced', 'claim 1 10', 'push 1 10', 'store 1 10'], $this->steps);
        $this->assertTrue($this->gate->isOpen(time()), 'Store view 1 has read it, and no one waits for 2');
        $this->assertSame([2 => [7, 10]], array_map(static function (array $marks): array {
            ksort($marks);
            return array_keys($marks);
        }, $this->queued));
    }

    public function testEveryStoreViewOfTheDestinationIsWaitedForAlsoOneWithNothingToSend(): void
    {
        $this->everythingIsChanged();
        $this->readers = [1];
        $this->queued = [1 => [10 => $this->mark('t')]];

        $this->send();

        $this->assertSame([1 => [], 2 => [10]], $this->gate->unread());
        $this->assertFalse($this->gate->isOpen(time() + 1799));
    }

    public function testDeletionsAreRememberedAsSuch(): void
    {
        $this->everythingIsChanged();
        $this->read = false;
        $this->queued = [3 => [10 => $this->mark('t'), 11 => $this->mark('t', false, true)]];

        $this->send();

        $this->assertSame([11], $this->gate->deleted());
    }

    private function everythingIsChanged(): void
    {
        $this->filter->method('filter')->willReturnCallback(function (array $ids): array {
            $result = [];
            foreach ($ids as $storeId => $productIds) {
                $result[$storeId] = $this->changed($productIds);
                $result[$storeId]['moved_for_parents'] = array_values(
                    array_diff($productIds, $this->unmoved[$storeId] ?? [])
                );
            }
            return $result;
        });
    }

    /**
     * @param int[] $ids
     * @return array<string, array<int, int|string|null>>
     */
    private function changed(array $ids): array
    {
        return [
            'changed' => $ids,
            'moved' => $ids,
            'moved_for_parents' => $ids,
            'hashes' => array_fill_keys($ids, 'new'),
            'stored' => array_fill_keys($ids, 'old'),
        ];
    }

    /**
     * @return array{forced: bool, deleted: bool, token: string}
     */
    private function mark(string $token, bool $forced = false, bool $deleted = false): array
    {
        return ['forced' => $forced, 'deleted' => $deleted, 'token' => $token];
    }

    private function queue(): CatalogCheckQueue
    {
        $queue = $this->createMock(CatalogCheckQueue::class);
        $queue->method('waiting')->willReturnCallback(function (array $storeIds): array {
            return array_values(array_intersect($storeIds, array_keys(array_filter($this->queued))));
        });
        $queue->method('next')->willReturnCallback(
            function (int $storeId, int $afterId, array $storeIds, int $limit): array {
                $this->assertSame(100, $limit);
                return array_intersect_key($this->queued, array_flip($storeIds));
            }
        );
        $queue->method('add')->willReturnCallback(function (int $storeId, array $ids, bool $forced): void {
            foreach ($ids as $id) {
                $this->steps[] = "queue $storeId $id" . ($forced ? ' forced' : '');
                $this->queued[$storeId][$id] = $this->mark('new', $forced);
            }
        });
        $queue->method('addDeleted')->willReturnCallback(function (int $storeId, array $ids): void {
            foreach ($ids as $id) {
                $this->steps[] = "queue $storeId $id deleted";
                $this->queued[$storeId][$id] = $this->mark('new', false, true);
            }
        });
        $queue->method('remove')->willReturnCallback(function (array $storeIds, array $ids, array $tokens): void {
            foreach ($storeIds as $storeId) {
                foreach ($ids as $id) {
                    if (in_array($this->queued[$storeId][$id]['token'] ?? null, $tokens, true)) {
                        unset($this->queued[$storeId][$id]);
                    }
                }
            }
            $this->queued = array_filter($this->queued);
        });

        return $queue;
    }

    private function send(int $runSeconds = 0, bool $locked = true): void
    {
        $stores = $this->createMock(CatalogCheckStores::class);
        $stores->method('sending')->willReturn([1, 2, 3]);
        $this->lock->method('lock')->willReturn($locked);
        $relations = $this->createMock(ProductRelations::class);
        $relations->method('parentsOf')->willReturnCallback(function (array $ids): array {
            return array_intersect_key($this->parents, array_flip($ids));
        });

        (new SendCheckedProducts(
            $stores,
            $this->queue(),
            $this->filter,
            $relations,
            $this->notifier,
            $this->gate,
            $this->order,
            $this->lock,
            new NullLogger(),
            $runSeconds
        ))->execute();
    }
}
