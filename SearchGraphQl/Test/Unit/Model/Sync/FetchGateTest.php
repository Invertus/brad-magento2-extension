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
        $this->gate->close([1, 2], 1000);
        $this->assertFalse($this->gate->isOpen(1000));
    }

    public function testStaysClosedAfterAReadForAsLongAsTheBatchHasTaken(): void
    {
        $this->gate->close([1, 2], 1000);
        $this->gate->noteRead(1, [2, 1], 1020);
        $this->assertFalse($this->gate->isOpen(1039));
        $this->assertTrue($this->gate->isOpen(1040));

        // The second language's read starts the wait again.
        $this->gate->noteRead(1, [1, 2], 1038);
        $this->assertFalse($this->gate->isOpen(1040));
        $this->assertTrue($this->gate->isOpen(1076));
    }

    public function testAReadOfOtherProductsOrOfAPartOnlyChangesNothing(): void
    {
        $this->gate->close([1, 2], 1000);
        $this->gate->noteRead(1, [1], 1010);
        $this->gate->noteRead(1, [3, 4], 1010);

        $this->assertFalse($this->gate->isOpen(1100));
    }

    public function testABatchReadInPartsAndTogetherWithOtherProductsCountsOnceItIsCovered(): void
    {
        $this->gate->close([1, 2, 3], 1000);
        $this->gate->noteRead(1, [1, 9], 1005);
        // Another language's part is no part of this one.
        $this->gate->noteRead(2, [2, 3], 1006);
        $this->assertFalse($this->gate->isOpen(1100));

        $this->gate->noteRead(1, [2, 3, 8], 1010);
        $this->assertFalse($this->gate->isOpen(1019));
        $this->assertTrue($this->gate->isOpen(1020));
    }

    public function testALateReadOfAnEarlierBatchDoesNotOpenTheNextOne(): void
    {
        $this->gate->close([1, 2], 1000);
        $this->gate->noteRead(1, [1, 2], 1010);
        $read = $this->flags['bradsearch_catalog_check_read'];
        $this->gate->close([5, 6], 1020);
        $this->flags['bradsearch_catalog_check_read'] = $read;

        $this->assertFalse($this->gate->isOpen(1100));
    }

    public function testARefusedBatchOpensTheGateAtOnce(): void
    {
        $this->gate->close([1, 2], 1000);
        $this->gate->reopen();

        $this->assertTrue($this->gate->isOpen(1000));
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
        $this->gate->close([1, 2], 1000);

        $this->assertFalse($this->gate->isOpen(2799));
        $this->assertTrue($this->gate->isOpen(2800));
    }
}
