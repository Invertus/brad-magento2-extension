<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\SendOrder;
use PHPUnit\Framework\TestCase;

class SendOrderTest extends TestCase
{
    use InMemoryFlags;

    private SendOrder $order;

    protected function setUp(): void
    {
        $this->order = new SendOrder($this->flagManager());
    }

    public function testStoreViewsTakeTurns(): void
    {
        $turns = [];
        for ($i = 0; $i < 5; $i++) {
            $turns[] = $storeId = (int)$this->order->next([2 => 'b', 1 => 'a', 3 => 'c'], 0);
            $this->order->taken($storeId, 10);
        }

        $this->assertSame([1, 2, 3, 1, 2], $turns);
    }

    public function testAStoreViewGoesOnAfterItsOwnLastProduct(): void
    {
        $this->order->taken(1, 250);
        $this->order->taken(2, 7);

        $this->assertSame([250, 7, 0], [$this->order->after(1), $this->order->after(2), $this->order->after(3)]);
    }

    public function testAFailedStoreWaitsLongerEachTimeAndTheOthersGoOn(): void
    {
        $this->order->failed('a', 0);
        $this->assertSame(2, $this->order->next([1 => 'a', 2 => 'b'], 599));
        $this->assertNull($this->order->next([1 => 'a'], 599));
        $this->assertSame(1, $this->order->next([1 => 'a'], 600));

        $this->order->failed('a', 600);
        $this->assertNull($this->order->next([1 => 'a'], 1799));
        $this->assertSame(1, $this->order->next([1 => 'a'], 1800));

        for ($i = 0; $i < 50; $i++) {
            $this->order->failed('a', 1800);
        }
        $this->assertNull($this->order->next([1 => 'a'], 1800 + 21599));
        $this->assertSame(1, $this->order->next([1 => 'a'], 1800 + 21600));
    }

    public function testASuccessEndsTheWaiting(): void
    {
        $this->order->failed('a', 0);
        $this->order->failed('a', 0);
        $this->order->succeeded('a');
        $this->assertSame(1, $this->order->next([1 => 'a'], 0));

        $this->order->failed('a', 0);
        $this->assertSame(1, $this->order->next([1 => 'a'], 600));
    }

    /**
     * A store view BradSearch does not read, next to one it does, at the same BradSearch store
     */
    public function testAStoreViewCanRestOnItsOwn(): void
    {
        $this->order->failed('2', 0);

        $this->assertSame([false, true], [$this->order->isResting('1', 599), $this->order->isResting('2', 599)]);
        $this->assertFalse($this->order->isResting('2', 600));
        $this->assertSame(1, $this->order->next([1 => 'a', 2 => 'a'], 599));
        $this->assertNull($this->order->next([2 => 'a'], 599));

        $this->order->succeeded('2');
        $this->assertSame(2, $this->order->next([2 => 'a'], 1));
    }

    /**
     * A store BradSearch asked to wait has not failed: the wait is BradSearch's, and a later failure rests as a first one.
     */
    public function testAStoreAskedToWaitRestsThatLongAndCountsNoFailure(): void
    {
        $this->order->rest('a', 30);
        $this->assertNull($this->order->next([1 => 'a'], 29));
        $this->assertSame(1, $this->order->next([1 => 'a'], 30));

        $this->order->failed('a', 100);
        $this->assertSame(1, $this->order->next([1 => 'a'], 700));
    }

    /**
     * Half of the 10 pushes a minute BradSearch takes for a store; the other half is for real-time sync.
     */
    public function testAStoreIsPushedAtMostEvery12Seconds(): void
    {
        $this->assertTrue($this->order->mayPush('a', 0));
        $this->order->pushed('a', 100);

        $this->assertFalse($this->order->mayPush('a', 111));
        $this->assertTrue($this->order->mayPush('b', 111));
        $this->assertTrue($this->order->mayPush('a', 112));
    }
}
