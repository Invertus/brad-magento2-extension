<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\FetchGate;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;

class FetchGateTest extends TestCase
{
    private FetchGate $gate;

    protected function setUp(): void
    {
        $flags = [];
        $manager = $this->createMock(FlagManager::class);
        $manager->method('getFlagData')->willReturnCallback(static function (string $code) use (&$flags) {
            return $flags[$code] ?? null;
        });
        $manager->method('saveFlag')->willReturnCallback(static function (string $code, $value) use (&$flags): bool {
            $flags[$code] = $value;
            return true;
        });
        $this->gate = new FetchGate($manager);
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
        $this->gate->noteRead([2, 1], 1020);
        $this->assertFalse($this->gate->isOpen(1039));
        $this->assertTrue($this->gate->isOpen(1040));

        // The second language's read starts the wait again.
        $this->gate->noteRead([1, 2], 1038);
        $this->assertFalse($this->gate->isOpen(1040));
        $this->assertTrue($this->gate->isOpen(1076));
    }

    public function testAReadOfOtherProductsChangesNothing(): void
    {
        $this->gate->close([1, 2], 1000);
        $this->gate->noteRead([1], 1010);
        $this->gate->noteRead([1, 2, 3], 1010);

        $this->assertFalse($this->gate->isOpen(1100));
    }

    public function testABatchThatIsNeverReadDoesNotStopTheCheckForGood(): void
    {
        $this->gate->close([1, 2], 1000);

        $this->assertFalse($this->gate->isOpen(2799));
        $this->assertTrue($this->gate->isOpen(2800));
    }
}
