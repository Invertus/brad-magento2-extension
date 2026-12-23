<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheck;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckQueue;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckReport;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use BradSearch\SearchGraphQl\Model\Sync\FailedRanges;
use BradSearch\SearchGraphQl\Model\Sync\ProductRelations;
use BradSearch\SearchGraphQl\Model\Sync\RelatedDataReader;
use BradSearch\SearchGraphQl\Model\Sync\RelatedFingerprints;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CatalogCheckTest extends TestCase
{
    use InMemoryFlags;

    private const COUNTS = [
        'checked' => 0, 'different' => 0, 'no_stored_hash' => 0, 'related' => 0, 'deleted' => 0,
        'deletions_held' => 0, 'names_held' => 0, 'failed' => 0,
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

    /** @var int[] Changed products where nothing moved that a parent uses */
    private array $unusedByParents = [];

    /** @var array<string, array<int, string>> type => id => hash now */
    private array $names = ['category' => [], 'option' => [], 'attribute' => []];

    /** @var array<string, array<int, string>> type => id => hash last handled */
    private array $storedNames = [];

    /** @var array<int, string> product id => hash of its rows now */
    private array $rows = [];

    private bool $seen = true;

    /** @var array<int, bool> product id => whether its deletion is held */
    private array $deletions = [];

    /** @var array<int, array{0: int, 1: string, 2: string}> store id, reason, ids */
    private array $reported = [];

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
        $this->fingerprints->method('hold')->willReturnCallback(
            function (int $storeId, string $type, array $ids): void {
                $this->writes[] = "hold $storeId $type " . count($ids);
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
                1 => $this->filtered([20, 30]),
                2 => $this->filtered([10, 20, 30]),
            ]);

        $counts = $check->check([1, 2], [1], []);

        $this->assertSame(['queue 1 20', 'queue deleted 1 30'], $this->writes);
        $this->assertSame(
            ['checked' => 3, 'different' => 2, 'no_stored_hash' => 1, 'deleted' => 1] + self::COUNTS,
            $this->sorted($counts[1])
        );
        $this->assertSame(
            ['checked' => 2, 'different' => 2, 'no_stored_hash' => 1] + self::COUNTS,
            $this->sorted($counts[2])
        );
        $this->assertSame(
            [[1, 'different', '20'], [2, 'different', '10,20'], [1, 'deleted', '30']],
            $this->reported
        );
    }

    public function testAStoreWideChangeQueuesTheCatalogForcedAndADeletedProductOnlyIfThatWasNotSent(): void
    {
        $check = $this->check([10, 20], [1 => [10, 20, 30, 31]]);
        $this->changed([20, 31]);

        $check->check([1], [1], [1]);

        $this->assertSame(['queue 1 10,20 forced', 'queue 1 20', 'save 1 product 30', 'queue deleted 1 31'], $this->writes);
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

    public function testOnlyWhatAParentUsesQueuesIt(): void
    {
        $this->parents = [20 => [10], 30 => [11], 40 => [12], 50 => [13], 60 => [14]];
        $this->unusedByParents = [20];
        $url = str_repeat('a', 16);
        $price = str_repeat('b', 16);
        $this->rows = [40 => 'a new URL is16ch' . $price, 50 => $url . 'a new tier price', 60 => $url . $price];
        $this->storedNames['product'] = [40 => $url . $price, 50 => $url . $price];
        $this->names['category'] = [3 => 'new name'];
        $this->storedNames['category'] = [3 => 'old name'];
        $this->uses(['category' => [30]]);
        $check = $this->check([10, 11, 12, 13, 14, 20, 30, 40, 50, 60], [1 => [10, 11, 12, 13, 14, 20, 30, 40, 50, 60]]);
        $this->changed([20]);

        $check->check([1], [1], []);

        $this->assertSame('queue 1 40,50,60,30,13,14 forced', $this->writes[0]);
        $this->assertSame('queue 1 20', $this->writes[1]);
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
        $this->assertSame([[1, 'related', '20']], $this->reported);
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

    /**
     * The rename is undone, so no name differs any more; BradSearch read the product before that.
     */
    public function testAProductReadWhileANameWasAnotherIsSentThoughTheNameIsBack(): void
    {
        $this->names['category'] = $this->storedNames['category'] = [3 => 'right'];
        $this->rows = [10 => 'url a', 20 => 'url b'];
        $this->storedNames['product'] = [10 => 'url a', 20 => RelatedFingerprints::READ];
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

    /**
     * The whole change was found again every night before, as long as one group failed.
     */
    public function testOnlyTheProductsOfAFailedGroupWaitForTheNextCheck(): void
    {
        $this->names['category'] = [3 => 'new name'];
        $this->storedNames['category'] = [3 => 'old name'];
        $this->reader->method('productsUsing')->willReturnCallback(
            static function (string $type, array $ids, array $productIds): array {
                return empty($ids) ? [] : array_values(array_intersect([7, 1200], $productIds));
            }
        );
        $check = $this->check(range(1, 1500), [1 => []]);
        $fail = true;
        $this->filter->method('filter')->willReturnCallback(function (array $ids) use (&$fail): array {
            if ($fail && $ids[1][0] === 1) {
                throw new \RuntimeException('deadlock');
            }
            return [1 => $this->filtered([])];
        });

        $counts = $check->check([1], [1], [1]);

        $this->assertSame(1000, $counts[1]['failed']);
        $this->assertSame(500, $counts[1]['checked']);
        $this->assertSame(
            ['queue 1 ' . implode(',', range(1001, 1500)) . ' forced', 'save 1 category 3'],
            $this->writes
        );

        $fail = false;
        $this->writes = [];
        $this->names['category'] = $this->storedNames['category'] = [3 => 'new name'];
        $check->check([1], [1], []);
        $this->assertSame(['queue 1 ' . implode(',', range(1, 1000)) . ' forced'], $this->writes);

        $this->writes = [];
        $check->check([1], [1], []);
        $this->assertSame([], $this->writes);
    }

    public function testARenameIsCaughtUpOnForTheProductsOfTheFailedGroupThatShowIt(): void
    {
        $this->names['category'] = [3 => 'new name'];
        $this->storedNames['category'] = [3 => 'old name'];
        $this->uses(['category' => [7]]);
        $check = $this->check([7, 8], [1 => []]);
        $this->filter->method('filter')->willReturnOnConsecutiveCalls(
            $this->throwException(new \RuntimeException('deadlock')),
            [1 => $this->filtered([])]
        );
        $check->check([1], [1], []);

        $this->writes = [];
        $this->storedNames['category'] = [3 => 'new name'];
        $check->check([1], [1], []);

        $this->assertSame(['queue 1 7 forced'], $this->writes);
    }

    public function testAStoreViewIsNotSeenBeforeEveryGroupWasChecked(): void
    {
        $this->seen = false;
        $check = $this->check([10], [1 => [10]]);
        $this->filter->method('filter')->willReturnOnConsecutiveCalls(
            $this->throwException(new \RuntimeException('deadlock')),
            [1 => $this->filtered([])]
        );

        $check->check([1], [], []);
        $this->assertNotContains('seen 1', $this->writes);

        $check->check([1], [], []);
        $this->assertContains('seen 1', $this->writes);
    }

    /**
     * The full sync after it reads those products too.
     */
    public function testABaselineForgetsWhatAnEarlierCheckCouldNotLookAt(): void
    {
        $this->flags['bradsearch_catalog_check_failed_1'] = [['from' => 10, 'to' => 20, 'names' => [], 'forced' => true]];
        $check = $this->check([10, 20], [1 => [10, 20]]);
        $this->changed([]);

        $check->baseline([1]);
        $this->writes = [];
        $check->check([1], [1], []);

        $this->assertSame([], $this->writes);
    }

    public function testThePauseIsHalfASecondUnlessConfigured(): void
    {
        $parameters = (new \ReflectionMethod(CatalogCheck::class, '__construct'))->getParameters();

        $this->assertSame(500, end($parameters)->getDefaultValue());
    }

    public function testTheDatabaseGetsAPauseAfterEveryGroup(): void
    {
        $check = $this->check(range(1, 1500), [1 => []], 50);
        $this->changed([]);
        $start = microtime(true);

        $check->check([1], [], []);

        $this->assertGreaterThan(0.1, microtime(true) - $start);
    }

    public function testAnEmptyCatalogStopsTheCheck(): void
    {
        $check = $this->check([], [1 => [10, 20]]);
        $this->filter->expects($this->never())->method('filter');

        $this->expectExceptionMessage('The catalog reads as empty');
        $check->check([1], [1], []);
    }

    public function testManyDeletionsAtOnceAreHeldAndTheRestIsStillSent(): void
    {
        $check = $this->check(range(1, 300), [1 => range(1, 900)]);
        $this->changed(range(290, 900));

        $counts = $check->check([1], [1], []);

        $this->assertSame(
            ['queue 1 ' . implode(',', range(290, 300)), 'hold 1 ' . implode(',', range(301, 900))],
            $this->writes
        );
        $this->assertSame(600, $counts[1]['deletions_held']);
        $this->assertSame(0, $counts[1]['deleted']);
        $this->assertSame(11, $counts[1]['different']);
    }

    /**
     * BradSearch holds real-time deletions above 1% of the store and at least 500 in 24 hours as well.
     */
    public function testFiveHundredDeletionsAreSentAndOneMoreIsNot(): void
    {
        $check = $this->check([1], [1 => range(2, 501)]);
        $this->changed(range(2, 501));
        $check->check([1], [1], []);
        $this->assertSame(['queue deleted 1 ' . implode(',', range(2, 501))], $this->writes);

        $this->writes = [];
        $this->filter = $this->createMock(ChangeFilter::class);
        $this->changed(range(2, 502));
        $check = $this->check([1], [1 => range(2, 502)]);
        $check->check([1], [1], []);
        $this->assertSame(['hold 1 ' . implode(',', range(2, 502))], $this->writes);
    }

    /**
     * Above 50,000 products the share decides: 1% of the products checked, the gone ones included
     */
    public function testInALargeCatalogOnePercentIsSentAndOneMoreIsNot(): void
    {
        $catalog = range(1, 59400);
        $check = $this->check($catalog, [1 => range(1, 60000)]);
        $this->changed(range(59401, 60000));
        $check->check([1], [1], []);
        $this->assertSame(['queue deleted 1 ' . implode(',', range(59401, 60000))], $this->writes);

        $this->writes = [];
        $this->filter = $this->createMock(ChangeFilter::class);
        $this->changed(range(59400, 60000));
        $check = $this->check(range(1, 59399), [1 => range(1, 60000)]);
        $check->check([1], [1], []);
        $this->assertSame(['hold 1 ' . implode(',', range(59400, 60000))], $this->writes);
    }

    public function testALaterDeletionIsSentWhileEarlierOnesAreHeld(): void
    {
        $this->deletions = array_fill_keys(range(301, 600), true);
        $check = $this->check(range(1, 299), [1 => range(1, 600)]);
        $this->changed(range(300, 600));

        $counts = $check->check([1], [1], []);

        $this->assertSame(['queue deleted 1 300'], $this->writes);
        $this->assertSame(300, $counts[1]['deletions_held']);
        $this->assertSame(1, $counts[1]['deleted']);
    }

    public function testAHeldDeletionOfAProductThatIsBackIsReleased(): void
    {
        $this->deletions = [10 => true, 30 => true, 31 => false];
        $check = $this->check([10], [1 => [10, 30, 31]]);
        $this->changed([30, 31]);

        $check->check([1], [1], []);

        $this->assertSame(['release 1 10'], $this->writes);
    }

    public function testInReportModeManyDeletionsAreHeldTooAndNoneIsQueued(): void
    {
        $check = $this->check([1], [1 => range(1, 600)]);
        $this->changed(range(2, 600));

        $counts = $check->check([1], [], []);

        $this->assertSame(['hold 1 ' . implode(',', range(2, 600))], $this->writes);
        $this->assertSame(599, $counts[1]['deletions_held']);
    }

    /**
     * The gone ones are held; the renamed one among the rest, and every other type, still counts.
     */
    public function testMostNamesGoneHoldsOnlyThose(): void
    {
        $this->storedNames['option'] = array_fill(1, 150, 'a');
        $this->names['option'] = [1 => 'b'] + array_fill(2, 48, 'a');
        $this->names['category'] = [3 => 'new name'];
        $this->uses(['option' => [10], 'category' => [20]]);
        $check = $this->check([10, 20], [1 => []]);
        $this->changed([]);

        $counts = $check->check([1], [1], []);

        $this->assertSame(
            ['hold 1 option 101', 'queue 1 20,10 forced', 'save 1 category 3', 'save 1 option 1'],
            $this->writes
        );
        $this->assertSame(101, $counts[1]['names_held']);
    }

    public function testHeldNamesWaitAndAcceptedOnesAreHandledAsDeleted(): void
    {
        $this->storedNames['option'] = [1 => 'held', 2 => 'accepted', 3 => 'a'];
        $this->names['option'] = [3 => 'a'];
        $this->uses(['option' => [10]]);
        $check = $this->check([10], [1 => []]);
        $this->changed([]);

        $counts = $check->check([1], [1], []);

        $this->assertSame(['queue 1 10 forced', 'save 1 option 2'], $this->writes);
        $this->assertSame(1, $counts[1]['names_held']);
    }

    public function testRowsOfAProductWhoseDeletionWasSentAreRemoved(): void
    {
        $check = $this->check([10], [1 => [10, 30, 31]]);
        // 30 is gone and that is stored, 31 is gone and was not sent yet.
        $this->changed([31]);
        $this->filter->expects($this->once())->method('drop')->with([30 => 'hash 30'], 1);

        $check->check([1], [1], []);

        $this->assertSame(['save 1 product 30', 'queue deleted 1 31'], $this->writes);
    }

    public function testInReportModeNoRowsAreRemoved(): void
    {
        $check = $this->check([10], [1 => [10, 30]]);
        $this->changed([]);
        $this->filter->expects($this->never())->method('drop');

        $check->check([1], [], []);

        $this->assertSame([], $this->writes);
    }

    public function testBaselineStoresEverythingAndQueuesNothing(): void
    {
        $this->names['category'] = [3 => 'name'];
        $this->storedNames['category'] = [5 => 'gone'];
        $this->rows = [10 => 'url'];
        $check = $this->check([10, 20], [1 => [10]]);
        $this->changed([20]);
        $this->filter->method('claim')->with([20 => 'old'], [20 => 'h'], 1)->willReturn('claim');
        $this->filter->expects($this->once())->method('store')->with([20 => 'h'], 1, 'claim');

        $check->baseline([1]);

        $this->assertSame(['save 1 category 3,5', 'save 1 product 10', 'seen 1'], $this->writes);
    }

    /**
     * @param int[] $productIds
     */
    private function changed(array $productIds): void
    {
        $this->filter->method('filter')->willReturn([1 => $this->filtered($productIds)]);
    }

    /**
     * @param int[] $productIds
     * @return array<string, array<int, int|string|null>>
     */
    private function filtered(array $productIds): array
    {
        return [
            'changed' => $productIds,
            'moved' => $productIds,
            'moved_for_parents' => array_values(array_diff($productIds, $this->unusedByParents)),
            'hashes' => array_fill_keys($productIds, 'h'),
            'stored' => array_fill_keys($productIds, 'old'),
        ];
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
    private function check(array $catalog, array $stored, int $pauseMilliseconds = 0): CatalogCheck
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
            $select->method('limit')->willReturnCallback(function (int $limit) use ($select): Select {
                $this->assertSame(1000, $limit, 'products read and hashed at once');
                return $select;
            });
            $select->method('__toString')->willReturnCallback(static function () use ($query): string {
                return (string)json_encode($query->getArrayCopy());
            });
            return $select;
        });
        $after = static function (array $ids, Select $select): array {
            $afterId = json_decode((string)$select, true)['after'];
            return array_slice(array_filter($ids, static function (int $id) use ($afterId): bool {
                return $id > $afterId;
            }), 0, 1000);
        };
        $connection->method('fetchCol')->willReturnCallback(
            static function (Select $select) use ($catalog, $after): array {
                return $after($catalog, $select);
            }
        );
        $connection->method('fetchPairs')->willReturnCallback(
            static function (Select $select) use ($stored, $after): array {
                $ids = $after($stored[json_decode((string)$select, true)['store']], $select);
                return array_combine($ids, array_map(static function (int $id): string {
                    return "hash $id";
                }, $ids));
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $queue = $this->createMock(CatalogCheckQueue::class);
        $queue->method('deletions')->willReturnCallback(function (): array {
            return $this->deletions;
        });
        foreach (['add' => 'queue', 'addDeleted' => 'queue deleted', 'hold' => 'hold', 'release' => 'release'] as $method => $word) {
            $queue->method($method)->willReturnCallback(
                function (int $storeId, array $ids, bool $forced = false) use ($word): void {
                    if (!empty($ids)) {
                        $this->writes[] = "$word $storeId " . implode(',', $ids) . ($forced ? ' forced' : '');
                    }
                }
            );
        }

        $relations = $this->createMock(ProductRelations::class);
        $relations->method('parentsOf')->willReturnCallback(function (array $ids): array {
            return array_intersect_key($this->parents, array_flip($ids));
        });
        $report = $this->createMock(CatalogCheckReport::class);
        $report->method('add')->willReturnCallback(function (int $storeId, string $reason, array $ids): void {
            if (!empty($ids)) {
                $this->reported[] = [$storeId, $reason, implode(',', $ids)];
            }
        });

        return new CatalogCheck(
            $resource,
            $this->filter,
            $queue,
            $relations,
            $this->reader,
            $this->fingerprints,
            new FailedRanges($this->flagManager()),
            $report,
            new NullLogger(),
            $pauseMilliseconds
        );
    }
}
