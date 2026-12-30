<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\FailedRanges;
use PHPUnit\Framework\TestCase;

class FailedRangesTest extends TestCase
{
    use InMemoryFlags;

    private FailedRanges $ranges;

    protected function setUp(): void
    {
        $this->ranges = new FailedRanges($this->flagManager());
    }

    public function testKeepsWhatTheFailedProductsMayHaveMissedAndForgetsItOnceTheyAreRead(): void
    {
        $this->ranges->replace(1, [1 => 1000], ['category' => [3], 'option' => []], true);
        $this->assertSame(
            [['from' => 1, 'to' => 1000, 'names' => ['category' => [3]], 'forced' => true]],
            $this->ranges->get(1)
        );
        $this->assertSame([], $this->ranges->get(2));

        $this->ranges->replace(1, [], [], false);
        $this->assertSame([], $this->ranges->get(1));
    }

    public function testARangeThatFailsAgainKeepsItsEarlierChangesForTheFailedPartOnly(): void
    {
        $this->ranges->replace(1, [1 => 1000], [], true);
        $this->ranges->replace(1, [501 => 1500], ['category' => [3]], false);

        $this->assertSame([
            ['from' => 501, 'to' => 1500, 'names' => ['category' => [3]], 'forced' => false],
            ['from' => 501, 'to' => 1000, 'names' => [], 'forced' => true],
        ], $this->ranges->get(1));
    }

    public function testAFailureWithNothingToCatchUpOnIsNotKept(): void
    {
        $this->ranges->replace(1, [1 => 1000], ['category' => []], false);

        $this->assertSame([], $this->flags);
    }
}
