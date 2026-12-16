<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CatalogCheckTest extends TestCase
{
    /** @var ChangeFilter&MockObject */
    private $filter;

    /** @var array<int, array{0: int, 1: int[], 2: bool}> */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->filter = $this->createMock(ChangeFilter::class);
    }

    public function testQueuesTheDifferencesOfTheStoreViewsThatSendAndCountsThemAll(): void
    {
        // 30 has only a stored hash: deleted from the catalog. Store 2 never had one for it.
        $check = $this->check([10, 20], [1 => [10, 30], 2 => [10]]);
        $this->filter->expects($this->once())->method('filter')
            ->with([1 => [10, 20, 30], 2 => [10, 20, 30]])
            ->willReturn([
                1 => ['changed' => [20, 30], 'hashes' => [20 => 'a', 30 => 'b']],
                2 => ['changed' => [10, 20, 30], 'hashes' => [10 => 'c', 20 => 'd', 30 => 'e']],
            ]);

        $counts = $check->check([1, 2], [1], []);

        $this->assertSame([[1, [20, 30], false]], $this->queued);
        $this->assertSame(
            ['checked' => 3, 'different' => 2, 'no_stored_hash' => 1, 'deleted' => 1, 'failed' => 0],
            $counts[1]
        );
        $this->assertSame(
            ['checked' => 2, 'different' => 2, 'no_stored_hash' => 1, 'deleted' => 0, 'failed' => 0],
            $counts[2]
        );
    }

    public function testAStoreWideChangeQueuesEveryProductForced(): void
    {
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->filter->method('filter')->willReturn([1 => ['changed' => [20], 'hashes' => [20 => 'a']]]);

        $check->check([1], [1], [1]);

        $this->assertSame([[1, [20], false], [1, [10, 20], true]], $this->queued);
    }

    public function testAStoreWideChangeSendsADeletedProductOnlyIfItsDeletionWasNotSent(): void
    {
        $check = $this->check([10], [1 => [10, 30, 31]]);
        $this->filter->method('filter')->willReturn([1 => ['changed' => [31], 'hashes' => [31 => 'a']]]);

        $check->check([1], [1], [1]);

        $this->assertSame([[1, [31], false], [1, [10], true]], $this->queued);
    }

    public function testAGroupThatFailsIsCountedAndTheNextOneStillChecked(): void
    {
        $check = $this->check(range(1, 1500), [1 => []]);
        $calls = 0;
        $this->filter->method('filter')->willReturnCallback(static function (array $ids) use (&$calls): array {
            if (++$calls === 1) {
                throw new \RuntimeException('deadlock');
            }
            return [1 => ['changed' => [1500], 'hashes' => [1500 => 'a']]];
        });

        $counts = $check->check([1], [1], []);

        $this->assertSame(2, $calls);
        $this->assertSame([[1, [1500], false]], $this->queued);
        $this->assertSame(1000, $counts[1]['failed']);
        $this->assertSame(500, $counts[1]['checked']);
    }

    public function testBaselineStoresTheHashesAndQueuesNothing(): void
    {
        $check = $this->check([10, 20], [1 => [10]]);
        $this->filter->method('filter')->willReturn([1 => ['changed' => [20], 'hashes' => [20 => 'a']]]);
        $this->filter->expects($this->once())->method('store')->with([20 => 'a'], 1);

        $check->baseline([1]);

        $this->assertSame([], $this->queued);
    }

    /**
     * @param int[] $catalog
     * @param array<int, int[]> $stored store id => product ids
     */
    private function check(array $catalog, array $stored): CatalogCheck
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function (): Select {
            $query = new \ArrayObject();
            $select = $this->createMock(Select::class);
            $select->method('from')->willReturnCallback(static function (string $table) use ($query, $select): Select {
                $query['table'] = $table;
                return $select;
            });
            $select->method('where')->willReturnCallback(
                static function (string $condition, int $value) use ($query, $select): Select {
                    $query[$condition === 'store_id = ?' ? 'store' : 'after'] = $value;
                    return $select;
                }
            );
            $select->method('order')->willReturnSelf();
            $select->method('limit')->willReturnSelf();
            $select->method('__toString')->willReturnCallback(static function () use ($query): string {
                return (string)json_encode($query->getArrayCopy());
            });
            return $select;
        });
        $connection->method('fetchCol')->willReturnCallback(
            static function (Select $select) use ($catalog, $stored): array {
                $query = json_decode((string)$select, true);
                $ids = isset($query['store']) ? $stored[$query['store']] : $catalog;
                return array_slice(array_filter($ids, static function (int $id) use ($query): bool {
                    return $id > $query['after'];
                }), 0, 1000);
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $queue = $this->createMock(CatalogCheckQueue::class);
        $queue->method('add')->willReturnCallback(
            function (int $storeId, array $productIds, bool $forced = false): void {
                $this->queued[] = [$storeId, $productIds, $forced];
            }
        );

        return new CatalogCheck($resource, $this->filter, $queue, new NullLogger(), 0);
    }
}
