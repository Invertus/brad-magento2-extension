<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\FetchGate;
use PHPUnit\Framework\TestCase;

class FetchGateTest extends TestCase
{
    use InMemoryFlags;

    private FetchGate $gate;

    protected function setUp(): void
    {
        $this->gate = new FetchGate($this->flagManager());
    }

    public function testOpenBeforeTheFirstBatchAndClosedAfterIt(): void
    {
        $this->assertTrue($this->gate->isOpen(1000));
        $this->gate->close([1, 2], [], [1], 1000);
        $this->assertFalse($this->gate->isOpen(1000));
    }

    public function testStaysClosedAfterAReadForAsLongAsTheBatchHasTaken(): void
    {
        $this->gate->close([1, 2], [], [1], 1000);
        $this->gate->noteRead(1, [2, 1], 1020);
        $this->assertFalse($this->gate->isOpen(1039));
        $this->assertTrue($this->gate->isOpen(1040));

        // Real-time sync can have the same products read again and again: that is not this batch any more.
        $this->gate->noteRead(1, [1, 2], 1038);
        $this->assertTrue($this->gate->isOpen(1040));
    }

    /**
     * BradSearch reads its languages one after the other. Opened after the first, the next batch was read next to
     * the second.
     */
    public function testOpensOnlyWhenEveryStoreViewOfTheBatchHasReadIt(): void
    {
        $this->gate->close([1, 2], [], [1, 2, 3], 1000);
        $this->gate->noteRead(1, [1, 2], 1005);
        $this->gate->noteRead(2, [1, 2], 1040);
        $this->assertFalse($this->gate->isOpen(1500));

        // One BradSearch was not expected to read for does not count.
        $this->gate->noteRead(9, [1, 2], 1500);
        $this->assertFalse($this->gate->isOpen(1700));
        $this->assertArrayNotHasKey('bradsearch_catalog_check_read_9', $this->flags);

        $this->gate->noteRead(3, [1, 2], 1600);
        $this->assertFalse($this->gate->isOpen(2199));
        $this->assertTrue($this->gate->isOpen(2200));
        $this->assertSame([1 => [], 2 => [], 3 => []], $this->gate->unread());
    }

    public function testTheLastReadCountsWhicheverStoreViewItWasFor(): void
    {
        $this->gate->close([1], [], [1, 2], 1000);
        $this->gate->noteRead(2, [1], 1010);
        $this->gate->noteRead(1, [1], 1100);

        $this->assertFalse($this->gate->isOpen(1199));
        $this->assertTrue($this->gate->isOpen(1200));
    }

    public function testAReadOfOtherProductsOrOfAPartOnlyChangesNothing(): void
    {
        $this->gate->close([1, 2], [], [1], 1000);
        $this->gate->noteRead(1, [1], 1010);
        $this->gate->noteRead(1, [3, 4], 1010);

        $this->assertFalse($this->gate->isOpen(1100));
        $this->assertSame([1 => [2]], $this->gate->unread());
    }

    public function testABatchReadInPartsAndTogetherWithOtherProductsCountsOnceItIsCovered(): void
    {
        $this->gate->close([1, 2, 3], [], [1], 1000);
        $this->gate->noteRead(1, [1, 9], 1005);
        $this->gate->noteRead(1, [2, 3, 8], 1010);
        $this->assertFalse($this->gate->isOpen(1019));
        $this->assertTrue($this->gate->isOpen(1020));
    }

    public function testALateReadOfAnEarlierBatchDoesNotOpenTheNextOne(): void
    {
        $this->gate->close([1, 2], [], [1], 1000);
        $this->gate->noteRead(1, [1, 2], 1010);
        $read = $this->flags['bradsearch_catalog_check_read_1'];
        $this->gate->close([5, 6], [], [1], 1020);
        $this->flags['bradsearch_catalog_check_read_1'] = $read;

        $this->assertFalse($this->gate->isOpen(1100));
        $this->assertSame([1 => [5, 6]], $this->gate->unread());
    }

    public function testARefusedBatchOpensTheGateAtOnceAndLeavesNothingUnread(): void
    {
        $this->gate->close([1, 2], [2], [1], 1000);
        $this->assertSame([2], $this->gate->deleted());
        $this->gate->reopen();

        $this->assertTrue($this->gate->isOpen(1000));
        $this->assertSame([], $this->gate->unread());
        $this->assertSame([], $this->gate->deleted());
    }

    public function testStaysClosedWhileAFullSyncReadsItsPagesAndAWhileAfter(): void
    {
        $this->gate->noteFullSyncPage(1000);
        $this->assertFalse($this->gate->isOpen(1299));
        $this->gate->noteFullSyncPage(1290);
        $this->assertFalse($this->gate->isOpen(1589));
        $this->assertTrue($this->gate->isOpen(1590));
    }

    public function testNotEveryPageOfAFullSyncIsAWrite(): void
    {
        $this->gate->noteFullSyncPage(1000);
        $this->gate->noteFullSyncPage(1029);

        $this->assertSame(1000, $this->flags['bradsearch_catalog_check_full_sync']);
    }

    public function testABatchThatIsNeverReadDoesNotStopTheCheckForGood(): void
    {
        $this->gate->close([1, 2], [], [1, 2], 1000);
        $this->gate->noteRead(1, [1, 2], 2700);

        $this->assertFalse($this->gate->isOpen(2799));
        $this->assertTrue($this->gate->isOpen(2800));
        $this->assertSame([1 => [], 2 => [1, 2]], $this->gate->unread());
    }
}
