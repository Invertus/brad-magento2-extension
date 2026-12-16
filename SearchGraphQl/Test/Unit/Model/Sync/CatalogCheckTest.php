<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use BradSearch\SearchGraphQl\Model\Sync\ProductRelations;
use BradSearch\SearchGraphQl\Model\Sync\RelatedDataReader;
use BradSearch\SearchGraphQl\Model\Sync\RelatedFingerprints;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CatalogCheckTest extends TestCase
{
    private const COUNTS = [
        'checked' => 0, 'different' => 0, 'no_stored_hash' => 0, 'related' => 0, 'deleted' => 0,
        'deleted_refused' => 0, 'failed' => 0,
    ];

    /** @var ChangeFilter&MockObject */
    private $filter;

    /** @var RelatedDataReader&MockObject */
    private $reader;

    /** @var RelatedFingerprints&MockObject */
    private $fingerprints;

    /** @var string[] Every write in order: "queue STORE IDS [forced]", "save STORE TYPE IDS", "seen STORE" */
    private array $writes = [];

    /** @var array<int, int[]> child id => parent ids */
    private array $parents = [];

    /** @var array<string, array<int, string>> type => id => hash now */
    private array $names = ['category' => [], 'option' => [], 'attribute' => []];

    /** @var array<string, array<int, string>> type => id => hash last handled */
    private array $storedNames = [];

    /** @var array<int, string> product id => hash of its rows now */
    private array $rows = [];

    private bool $seen = true;

    /** @var array<int, array<string, mixed>> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->filter = $this->createMock(ChangeFilter::class);
        $this->reader = $this->createMock(RelatedDataReader::class);
        $this->reader->method('names')->willReturnCallback(function (string $type): array {
            return $this->names[$type];
        });
        $this->reader->method('productRows')->willReturnCallback(function (array $ids, array $storeIds): array {
            return array_fill_keys($storeIds, array_intersect_key($this->rows, array_flip($ids)));
        });
        $this->fingerprints = $this->createMock(RelatedFingerprints::class);
        $this->fingerprints->method('isSeen')->willReturnCallback(function (): bool {
            return $this->seen;
        });
        $this->fingerprints->method('stored')->willReturnCallback(function (int $storeId, string $type): array {
            return $this->storedNames[$type] ?? [];
        });
        $this->fingerprints->method('save')->willReturnCallback(
            function (int $storeId, string $type, array $hashes): void {
                if (!empty($hashes)) {
                    $this->writes[] = "save $storeId $type " . implode(',', array_keys($hashes));
                }
            }
        );
        $this->fingerprints->method('markSeen')->willReturnCallback(function (int $storeId): void {
            $this->writes[] = "seen $storeId";
        });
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

        $this->assertSame(['queue 1 20', 'queue 1 30'], $this->writes);
        $this->assertSame(
            ['checked' => 3, 'different' => 2, 'no_stored_hash' => 1, 'deleted' => 1] + self::COUNTS,
            $this->sorted($counts[1])
        );
        $this->assertSame(
            ['checked' => 2, 'different' => 2, 'no_stored_hash' => 1] + self::COUNTS,
            $this->sorted($counts[2])
        );
        $this->assertSame(['20', '30', '10,20'], array_column($this->logged, 'product_ids'));
    }

    public function testAStoreWideChangeQueuesTheCatalogForcedAndADeletedProductOnlyIfThatWasNotSent(): void
    {
        $check = $this->check([10, 20], [1 => [10, 20, 30, 31]]);
        $this->changed([20, 31]);

        $check->check([1], [1], [1]);

        $this->assertSame(['queue 1 10,20 forced', 'queue 1 20', 'queue 1 31'], $this->writes);
    }

    public function testTheParentOfAChangedProductIsQueuedBeforeIt(): void
    {
        $this->parents = [20 => [10]];
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([20]);

        $counts = $check->check([1], [1], []);

        $this->assertSame(['queue 1 10 forced', 'queue 1 20'], $this->writes);
        $this->assertSame(1, $counts[1]['related']);
    }

    public function testARenameQueuesTheProductsThatUseItBeforeItCountsAsHandled(): void
    {
        $this->names['category'] = [3 => 'new name', 4 => 'same'];
        $this->storedNames['category'] = [3 => 'old name', 4 => 'same', 5 => 'gone'];
        $this->uses(['category' => [20]]);
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([]);

        $check->check([1], [1], []);

        $this->assertSame(['queue 1 20 forced', 'save 1 category 3,5'], $this->writes);
    }

    public function testARenameInReportModeIsLoggedAndNotHandled(): void
    {
        $this->names['option'] = [3 => 'new name'];
        $this->storedNames['option'] = [3 => 'old name'];
        $this->uses(['option' => [20]]);
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([]);

        $check->check([1], [], []);

        $this->assertSame([], $this->writes);
        $this->assertSame([['store_id' => 1, 'reason' => 'related', 'product_ids' => '20']], $this->logged);
    }

    public function testAProductsOwnOtherRowsQueueItAndAreSavedAfterwards(): void
    {
        $this->rows = [10 => 'url a', 20 => 'url c'];
        $this->storedNames['product'] = [10 => 'url a', 20 => 'url b'];
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([]);

        $check->check([1], [1], []);

        $this->assertSame(['queue 1 20 forced', 'save 1 product 20'], $this->writes);
    }

    public function testTheFirstCheckOfAStoreViewOnlyStoresWhatItHasNotSeen(): void
    {
        $this->seen = false;
        $this->names['category'] = [3 => 'name'];
        $this->rows = [10 => 'url'];
        $check = $this->check([10], [1 => [10]]);
        $this->changed([]);

        $check->check([1], [], []);

        $this->assertSame(['save 1 category 3', 'save 1 product 10', 'seen 1'], $this->writes);
    }

    public function testAChangeSinceAFirstCheckThatStoppedHalfWayIsStillFound(): void
    {
        $this->seen = false;
        $this->rows = [10 => 'url b', 20 => 'url'];
        $this->storedNames['product'] = [10 => 'url a'];
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([]);

        $check->check([1], [1], []);

        $this->assertSame(
            ['queue 1 10 forced', 'save 1 product 10', 'save 1 product 20', 'seen 1'],
            $this->writes
        );
    }

    public function testACategoryCreatedSinceTheLastCheckCountsAsChanged(): void
    {
        $this->names['category'] = [9 => 'name'];
        $this->uses(['category' => [20]]);
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([]);

        $check->check([1], [1], []);

        $this->assertSame(['queue 1 20 forced', 'save 1 category 9'], $this->writes);
    }

    public function testAGroupThatFailsIsCountedAndRenamesAreNotHandledButTheNextOneIsStillChecked(): void
    {
        $this->names['category'] = [3 => 'new name'];
        $this->storedNames['category'] = [3 => 'old name'];
        $check = $this->check(range(1, 1500), [1 => []]);
        $calls = 0;
        $this->filter->method('filter')->willReturnCallback(static function () use (&$calls): array {
            if (++$calls === 1) {
                throw new \RuntimeException('deadlock');
            }
            return [1 => ['changed' => [1500], 'hashes' => [1500 => 'a']]];
        });

        $counts = $check->check([1], [1], []);

        $this->assertSame(['queue 1 1500'], $this->writes);
        $this->assertSame(1000, $counts[1]['failed']);
        $this->assertSame(500, $counts[1]['checked']);
    }

    public function testAnEmptyCatalogStopsTheCheck(): void
    {
        $check = $this->check([], [1 => [10, 20]]);
        $this->filter->expects($this->never())->method('filter');

        $this->expectExceptionMessage('The catalog reads as empty');
        $check->check([1], [1], []);
    }

    public function testHalfTheCatalogGoneIsNotTreatedAsDeleted(): void
    {
        $check = $this->check(range(1, 300), [1 => range(1, 600)]);
        $this->filter->method('filter')->willReturn([1 => ['changed' => range(290, 600), 'hashes' => []]]);

        $counts = $check->check([1], [1], []);

        $this->assertSame(['queue 1 ' . implode(',', range(290, 300))], $this->writes);
        $this->assertSame(300, $counts[1]['deleted_refused']);
        $this->assertSame(0, $counts[1]['deleted']);
        $this->assertSame(11, $counts[1]['different']);
    }

    public function testMostNamesGoneStopsTheCheck(): void
    {
        $this->storedNames['option'] = array_fill(1, 150, 'a');
        $this->names['option'] = array_fill(1, 49, 'a');
        $check = $this->check([10], [1 => [10]]);
        $this->filter->expects($this->never())->method('filter');

        $this->expectExceptionMessage('Only 49 of 150 known option entries were read');
        $check->check([1], [1], []);
    }

    public function testEveryIdIsLoggedAtMost500PerLine(): void
    {
        $check = $this->check(range(1, 1200), [1 => []]);
        $this->filter->method('filter')->willReturnCallback(static function (array $ids): array {
            return [1 => ['changed' => $ids[1], 'hashes' => []]];
        });

        $check->check([1], [], []);

        $lines = array_map(static function (array $line): array {
            return explode(',', $line['product_ids']);
        }, $this->logged);
        $this->assertLessThanOrEqual(500, max(array_map('count', $lines)));
        $this->assertEquals(range(1, 1200), array_merge(...$lines));
    }

    public function testBaselineStoresEverythingAndQueuesNothing(): void
    {
        $this->names['category'] = [3 => 'name'];
        $this->storedNames['category'] = [5 => 'gone'];
        $this->rows = [10 => 'url'];
        $check = $this->check([10, 20], [1 => [10]]);
        $this->changed([20]);
        $this->filter->expects($this->once())->method('store')->with([20 => 'h'], 1);

        $check->baseline([1]);

        $this->assertSame(['save 1 category 3,5', 'save 1 product 10', 'seen 1'], $this->writes);
    }

    /**
     * @param int[] $productIds
     */
    private function changed(array $productIds): void
    {
        $this->filter->method('filter')->willReturn([
            1 => ['changed' => $productIds, 'hashes' => array_fill_keys($productIds, 'h')],
        ]);
    }

    /**
     * @param array<string, int[]> $users type => products that use a changed one
     */
    private function uses(array $users): void
    {
        $this->reader->method('productsUsing')->willReturnCallback(
            static function (string $type, array $ids) use ($users): array {
                return empty($ids) ? [] : ($users[$type] ?? []);
            }
        );
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int> The ones above zero first, as the expectations are written
     */
    private function sorted(array $counts): array
    {
        return array_filter($counts) + self::COUNTS;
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
                if (!empty($productIds)) {
                    $this->writes[] = "queue $storeId " . implode(',', $productIds) . ($forced ? ' forced' : '');
                }
            }
        );

        $relations = $this->createMock(ProductRelations::class);
        $relations->method('parentsOf')->willReturnCallback(function (array $ids): array {
            return array_intersect_key($this->parents, array_flip($ids));
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $message, array $context): void {
            $this->logged[] = $context;
        });

        return new CatalogCheck(
            $resource,
            $this->filter,
            $queue,
            $relations,
            $this->reader,
            $this->fingerprints,
            $logger,
            0
        );
    }
}
