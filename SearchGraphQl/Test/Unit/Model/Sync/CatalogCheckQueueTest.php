<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * What is written when. What the queries return on a real database is in the integration tests.
 */
class CatalogCheckQueueTest extends TestCase
{
    /** @var AdapterInterface&MockObject */
    private $connection;

    /** @var array<int, array{0: array<int, array<string, int|string>>, 1: string[]}> rows and updated columns */
    private array $written = [];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows, array $fields): int {
                $this->written[] = [$rows, $fields];
                return count($rows);
            }
        );
    }

    public function testAnUnforcedMarkKeepsAnEarlierForcedOneAndAForcedOneSetsIt(): void
    {
        $this->queue()->add(1, [10]);
        $this->queue()->add(1, [10], true);

        $this->assertSame([0, ['token', 'deletion']], [$this->written[0][0][0]['forced'], $this->written[0][1]]);
        $this->assertSame(
            [1, ['forced', 'token', 'deletion']],
            [$this->written[1][0][0]['forced'], $this->written[1][1]]
        );
    }

    public function testEveryMarkHasANewToken(): void
    {
        $this->queue()->add(1, [10]);
        $this->queue()->add(1, [10]);

        $this->assertNotSame($this->written[0][0][0]['token'], $this->written[1][0][0]['token']);
        $this->assertContains('token', $this->written[1][1]);
    }

    public function testADeletionIsHeldOrToSendAndAProductThatIsBackIsNeither(): void
    {
        $this->queue()->hold(1, [10]);
        $this->queue()->addDeleted(1, [10]);
        $this->queue()->add(1, [10]);

        $this->assertSame([1, 2, 0], array_map(static function (array $write): int {
            return (int)$write[0][0]['deletion'];
        }, $this->written));
        foreach ($this->written as $write) {
            $this->assertContains('deletion', $write[1]);
        }
    }

    public function testManyProductsAreWrittenInBatches(): void
    {
        $this->queue()->add(1, range(1, 1001));

        $this->assertSame([1000, 1], array_map(static function (array $write): int {
            return count($write[0]);
        }, $this->written));
    }

    public function testOnlyTheMarksThatWereReadAreRemoved(): void
    {
        $this->connection->expects($this->once())->method('delete')->with(
            'bradsearch_catalog_check_queue',
            ['store_id IN (?)' => [1, 2], 'product_id IN (?)' => [10], 'token IN (?)' => ['t1']]
        );

        $this->queue()->remove([1, 2], [10], ['t1']);
    }

    public function testAcceptedDeletionsAreSent(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            'bradsearch_catalog_check_queue',
            ['deletion' => 2],
            ['deletion = ?' => 1]
        );

        $this->queue()->acceptDeletions();
    }

    /**
     * A run would pick the store view again and again and find nothing to send.
     */
    public function testAStoreViewWithOnlyHeldDeletionsIsNotWaiting(): void
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $wheres = [];
        $select->method('where')->willReturnCallback(
            static function (string $where, $value) use ($select, &$wheres): Select {
                $wheres[$where] = $value;
                return $select;
            }
        );
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls(false, '10');

        $this->assertSame([2], $this->queue()->waiting([1, 2]));
        $this->assertSame([0, 2], $wheres['deletion IN (?)'], 'not the held ones');
    }

    /**
     * Two store views can share a webhook while only one of them holds the deletion.
     */
    public function testAHeldDeletionOfAnotherStoreViewIsNotReturnedWithTheProduct(): void
    {
        $wheres = [];
        $this->connection->method('select')->willReturnCallback(function () use (&$wheres): Select {
            $wheres = [];
            $select = $this->createMock(Select::class);
            foreach (['from', 'order', 'limit'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->method('where')->willReturnCallback(
                static function (string $where, $value) use ($select, &$wheres): Select {
                    $wheres[$where] = $value;
                    return $select;
                }
            );
            return $select;
        });
        $this->connection->method('fetchCol')->willReturn(['10']);
        $this->connection->expects($this->once())->method('fetchAll')->willReturnCallback(
            function () use (&$wheres): array {
                $this->assertSame([1, 2], $wheres['store_id IN (?)']);
                $this->assertSame([0, 2], $wheres['deletion IN (?)'], 'not the held ones');
                return [['store_id' => '1', 'product_id' => '10', 'forced' => '0', 'deletion' => '2', 'token' => 't']];
            }
        );

        $this->assertSame(
            [1 => [10 => ['forced' => false, 'deleted' => true, 'token' => 't']]],
            $this->queue()->next(1, 0, [1, 2], 100)
        );
    }

    /**
     * Products that are queued again every night must not keep the ones behind them waiting.
     */
    public function testGoesOnAfterTheLastProductAndFromTheStartWhenThereIsNone(): void
    {
        $queries = [];
        $wheres = [];
        $this->connection->method('select')->willReturnCallback(function () use (&$wheres): Select {
            $wheres = [];
            $select = $this->createMock(Select::class);
            foreach (['from', 'order', 'limit'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->method('where')->willReturnCallback(static function (string $where) use ($select, &$wheres): Select {
                $wheres[] = $where;
                return $select;
            });
            return $select;
        });
        $this->connection->method('fetchCol')->willReturnCallback(static function () use (&$queries, &$wheres): array {
            $queries[] = in_array('product_id > ?', $wheres, true);
            return [];
        });

        $this->assertSame([], $this->queue()->next(1, 50, [1], 100));
        $this->assertTrue($queries[0]);
        $this->assertCount(2, $queries);
    }

    private function queue(): CatalogCheckQueue
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new CatalogCheckQueue($resource);
    }
}
