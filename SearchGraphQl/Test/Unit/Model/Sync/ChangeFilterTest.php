<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Api\ProductHashAttributeProviderInterface;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use BradSearch\SearchGraphQl\Model\Sync\ProductStateHasher;
use BradSearch\SearchGraphQl\Model\Sync\ProductStateReader;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ChangeFilterTest extends TestCase
{
    /** @var AdapterInterface&MockObject */
    private $connection;

    /** @var ProductStateReader&MockObject */
    private $reader;

    /** @var StoreManagerInterface&MockObject */
    private $storeManager;

    /** @var TimezoneInterface&MockObject */
    private $timezone;

    /** @var array<int, array<int, string>> store id => product id => stored hash */
    private array $stored = [];

    /** @var array<int, array<string, string>> product id => what the reader returns as its entity row */
    private array $catalog = [];

    /** @var array<int, array<string, array<int, string|null>>> product id => from|to => store id => date */
    private array $specialDates = [];

    /** @var array<int, array<int, array<string, string>>> product id => website id => date => rule price */
    private array $rules = [];

    /** @var bool What Magento's own date check answers for a special price */
    private bool $specialPriceApplies = false;

    /** @var array<int, array{0: mixed, 1: mixed, 2: mixed}> scope, from, to of each date check */
    private array $dateChecks = [];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method($this->anything())->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchAll')->willReturnCallback(function (): array {
            $rows = [];
            foreach ($this->stored as $storeId => $hashes) {
                foreach ($hashes as $productId => $hash) {
                    $rows[] = ['store_id' => (string)$storeId, 'product_id' => (string)$productId, 'hash' => $hash];
                }
            }
            return $rows;
        });

        $this->reader = $this->createMock(ProductStateReader::class);
        $this->reader->method('getAttributeIdsByType')->willReturn(['varchar' => [73]]);
        $this->reader->method('read')->willReturnCallback(function (array $productIds): array {
            return [
                'entity' => array_intersect_key($this->catalog, array_flip($productIds)),
                'rules' => $this->rules,
                'specialDates' => array_intersect_key($this->specialDates, array_flip($productIds)),
            ];
        });

        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturnCallback(function (int $storeId): Store {
            $store = $this->createMock(Store::class);
            $store->method('getWebsiteId')->willReturn($storeId === 1 ? 1 : 5);
            return $store;
        });

        $this->timezone = $this->createMock(TimezoneInterface::class);
        $this->timezone->method('scopeDate')->willReturn(new \DateTime('2026-11-11 10:00:00'));
        $this->timezone->method('isScopeDateInInterval')->willReturnCallback(function ($scope, $from, $to): bool {
            $this->dateChecks[] = [$scope, $from, $to];
            return $this->specialPriceApplies;
        });
    }

    public function testAForcedProductIsChangedEvenWithAnEqualHash(): void
    {
        $this->catalog = [10 => ['sku' => 'a'], 11 => ['sku' => 'b']];
        $filter = $this->filter();
        $this->stored[1] = $filter->filter([1 => [10, 11]])[1]['hashes'];

        $result = $filter->filter([1 => [10, 11]], [1 => [11]]);

        $this->assertSame([11], $result[1]['changed']);
        $this->assertSame($this->stored[1][11], $result[1]['hashes'][11]);
    }

    public function testASpecialPriceStartingIsAChangeWithNoOtherChange(): void
    {
        $this->catalog = [10 => ['sku' => 'a']];
        $this->specialDates = [10 => ['from' => [0 => '2026-11-12 00:00:00']]];
        $filter = $this->filter();
        $this->stored[1] = $filter->filter([1 => [10]])[1]['hashes'];

        $this->specialPriceApplies = true;
        $result = $filter->filter([1 => [10]]);

        $this->assertSame([10], $result[1]['changed']);
        $this->assertSame(['admin', '2026-11-12 00:00:00', null], $this->dateChecks[0]);
    }

    /**
     * Two store views in different timezones, checked at the same moments around midnight.
     */
    public function testACatalogRulePriceOfTheStoreViewsNewDayIsAChangeWithNoOtherChange(): void
    {
        $this->catalog = [10 => ['sku' => 'a']];
        $this->rules = [10 => [
            1 => ['2026-11-11' => '9.00', '2026-11-12' => '8.00'],
            5 => ['2026-11-11' => '9.00', '2026-11-12' => '8.00'],
        ]];
        $now = new \DateTimeImmutable('2026-11-11 21:30:00 UTC');
        $this->timezone = $this->createMock(TimezoneInterface::class);
        $this->timezone->method('scopeDate')->willReturnCallback(
            static function (int $storeId) use (&$now): \DateTimeImmutable {
                return $now->setTimezone(new \DateTimeZone($storeId === 1 ? 'Europe/Vilnius' : 'Europe/Stockholm'));
            }
        );
        $filter = $this->filter();
        $store = function () use ($filter): array {
            $changed = [];
            foreach ($filter->filter([1 => [10], 2 => [10]]) as $storeId => $result) {
                $changed[$storeId] = $result['changed'];
                $this->stored[$storeId] = $result['hashes'] + ($this->stored[$storeId] ?? []);
            }
            return $changed;
        };
        $store();

        $this->assertSame([1 => [], 2 => []], $store());
        $now = $now->modify('+1 hour');
        $this->assertSame([1 => [10], 2 => []], $store(), 'Past midnight in Vilnius only');
        $now = $now->modify('+1 hour');
        $this->assertSame([1 => [], 2 => [10]], $store(), 'Past midnight in Stockholm too');
    }

    public function testTheStoreViewsOwnSpecialPriceDatesWinEvenWhenEmpty(): void
    {
        $this->catalog = [10 => ['sku' => 'a']];
        $this->specialDates = [10 => [
            'from' => [0 => '2026-11-12 00:00:00', 1 => null],
            'to' => [0 => '2026-11-30 00:00:00'],
        ]];

        $this->filter()->filter([1 => [10], 2 => [10]]);

        $this->assertSame([
            ['admin', null, '2026-11-30 00:00:00'],
            ['admin', '2026-11-12 00:00:00', '2026-11-30 00:00:00'],
        ], $this->dateChecks);
    }

    public function testAProductWithoutSpecialPriceDatesIsNotChecked(): void
    {
        $this->catalog = [10 => ['sku' => 'a']];
        $this->specialDates = [10 => ['from' => [0 => null]]];

        $this->filter()->filter([1 => [10]]);

        $this->assertSame([], $this->dateChecks);
    }

    public function testForgetMakesTheStoredHashesUnknownInBatches(): void
    {
        $this->connection->method('isTableExists')->willReturn(true);
        $calls = [];
        $this->connection->method('update')->willReturnCallback(
            static function (string $table, array $set, array $where) use (&$calls): int {
                $calls[] = [$table, $where, $set['hash']];
                return 0;
            }
        );

        $this->filter()->forget(range(1, 1001), 7);

        $this->assertCount(2, $calls);
        $this->assertSame('bradsearch_product_state', $calls[0][0]);
        $this->assertSame(['store_id = ?' => 7, 'product_id IN (?)' => range(1, 1000)], $calls[0][1]);
        $this->assertSame(['store_id = ?' => 7, 'product_id IN (?)' => [1001]], $calls[1][1]);
        $this->assertStringStartsWith('unknown:', $calls[0][2]);
        // Never the same twice, or a claim could take one unknown state for another.
        $this->assertNotSame($calls[0][2], $calls[1][2]);
    }

    public function testForgetWithoutTheTableDoesNothing(): void
    {
        $this->connection->method('isTableExists')->willReturn(false);
        $this->connection->expects($this->never())->method('update');

        $this->filter()->forget([1], 7);
    }

    public function testOnlyProductsWhoseHashMovedAreChanged(): void
    {
        $this->catalog = [10 => ['sku' => 'a'], 11 => ['sku' => 'b'], 12 => ['sku' => 'c']];
        $filter = $this->filter();
        $first = $filter->filter([1 => [10, 11, 12]]);
        $this->stored[1] = $first[1]['hashes'];

        $this->catalog[11] = ['sku' => 'b2'];
        $second = $filter->filter([1 => [10, 11, 12]]);

        $this->assertSame([11], $second[1]['changed']);
        $this->assertSame([11], array_keys($second[1]['hashes']));
        $this->assertNotSame($first[1]['hashes'][11], $second[1]['hashes'][11]);
    }

    public function testAProductWithNoStoredHashIsChanged(): void
    {
        $this->catalog = [10 => ['sku' => 'a']];

        $result = $this->filter()->filter([1 => [10, 404]]);

        $this->assertSame([10, 404], $result[1]['changed']);
    }

    public function testEachStoreIsComparedWithItsOwnStoredHashes(): void
    {
        $this->catalog = [10 => ['sku' => 'a'], 11 => ['sku' => 'b']];
        $filter = $this->filter();
        $this->stored[1] = $filter->filter([1 => [10, 11]])[1]['hashes'];

        $result = $filter->filter([1 => [10, 11], 2 => [11]]);

        $this->assertSame([], $result[1]['changed']);
        $this->assertSame([11], $result[2]['changed']);
    }

    public function testEachStoreHashesWithItsOwnWebsiteAndDate(): void
    {
        $calls = [];
        $hasher = $this->createMock(ProductStateHasher::class);
        $hasher->method('hash')->willReturnCallback(
            function (array $state, int $productId, int $storeId, int $websiteId, string $date) use (&$calls): string {
                $calls[] = [$productId, $storeId, $websiteId, $date];
                return 'h';
            }
        );

        $this->filter([], [], $hasher)->filter([1 => [10], 2 => [10]]);

        $this->assertSame([[10, 1, 1, '2026-11-11'], [10, 2, 5, '2026-11-11']], $calls);
    }

    public function testReadsInBatchesWithTheDefaultScopeAndEveryStore(): void
    {
        $calls = [];
        $this->reader = $this->createMock(ProductStateReader::class);
        $this->reader->method('getAttributeIdsByType')->willReturn(['varchar' => [73]]);
        $this->reader->method('read')->willReturnCallback(
            function (array $productIds, array $storeIds, array $attributeIds, array $ruleDates) use (&$calls): array {
                $calls[] = [count($productIds), max($productIds), $storeIds, $attributeIds, $ruleDates];
                return [];
            }
        );

        $this->filter()->filter([1 => range(1, 1001), 2 => [5]]);

        $context = [[0, 1, 2], ['varchar' => [73]], [1 => ['2026-11-11'], 5 => ['2026-11-11']]];
        $this->assertSame(
            [array_merge([1000, 1000], $context), array_merge([1, 1001], $context)],
            $calls
        );
    }

    public function testAttributeCodesComeFromConfigAndFromEveryProviderForEveryStore(): void
    {
        $provider = $this->createMock(ProductHashAttributeProviderInterface::class);
        $provider->method('getAttributeCodes')->willReturnMap([[1, ['weight', 'length_1']], [2, ['weight']]]);

        $reader = $this->createMock(ProductStateReader::class);
        $asked = [];
        $reader->method('getAttributeIdsByType')->willReturnCallback(static function (array $codes) use (&$asked): array {
            $asked[] = $codes;
            return [];
        });
        $reader->method('read')->willReturn([]);
        $this->reader = $reader;

        $this->filter(['name' => 'name', 'status' => 'status'], ['shipping' => $provider])
            ->filter([1 => [10], 2 => [10]]);

        // What is read for both, then what store view 2's own hash is made of.
        $this->assertSame([['name', 'status', 'weight', 'length_1'], ['name', 'status', 'weight']], $asked);
    }

    /**
     * Verkter's adapter names special_price only for the store views that take it from the default store view.
     * The nightly check hashes every store view together, a read by BradSearch one alone.
     */
    public function testAStoreViewsHashIsTheSameWhicheverStoreViewsAreHashedWithIt(): void
    {
        $provider = $this->createMock(ProductHashAttributeProviderInterface::class);
        $provider->method('getAttributeCodes')->willReturnMap([[1, ['price', 'special_price']], [2, ['price']]]);
        $ids = ['name' => 73, 'price' => 77, 'special_price' => 78, 'weight' => 80];
        $this->reader = $this->createMock(ProductStateReader::class);
        $this->reader->method('getAttributeIds')->willReturnCallback(static function (array $codes) use ($ids): array {
            return array_values(array_intersect_key($ids, array_flip($codes)));
        });
        $this->reader->method('getAttributeIdsByType')->willReturnCallback(static function (array $codes) use ($ids): array {
            return ['varchar' => [73], 'decimal' => array_values(array_intersect_key($ids, array_flip($codes)))];
        });
        $values = [73 => [0 => 'a'], 77 => [0 => '100'], 78 => [0 => '80']];
        $this->reader->method('read')->willReturnCallback(
            static function (array $productIds, array $storeIds, array $byType) use (&$values): array {
                return ['attributes' => [10 => array_intersect_key($values, array_flip(array_merge(...array_values($byType))))]];
            }
        );
        $filter = $this->filter([], ['prices' => $provider]);
        $together = $filter->filter([1 => [10], 2 => [10]]);
        $this->stored = [1 => $together[1]['hashes'], 2 => $together[2]['hashes']];

        $this->assertSame([], $filter->filter([1 => [10]])[1]['changed']);
        $this->assertSame([], $filter->filter([2 => [10]])[2]['changed']);

        $values[78] = [0 => '70'];
        $result = $filter->filter([1 => [10], 2 => [10]]);
        $this->assertSame([[10], []], [$result[1]['changed'], $result[2]['changed']]);
        $values[73] = [0 => 'b'];
        $this->assertSame([10], $filter->filter([2 => [10]])[2]['changed'], 'An attribute no provider names');
    }

    /**
     * A bundle's price and stock come from its parts, their names and texts do not reach it.
     *
     * @dataProvider childChanges
     * @param array<string, mixed> $change
     */
    public function testOnlyWhatAParentsPriceOrStockComesFromCountsForTheParents(array $change, bool $forParents): void
    {
        $provider = $this->createMock(ProductHashAttributeProviderInterface::class);
        $provider->method('getAttributeCodes')->willReturn(['weight']);
        $ids = ['price' => 77, 'special_price' => 78, 'weight' => 80, 'tax_class_id' => 132, 'status' => 97];
        $state = [
            'entity' => [10 => ['sku' => 'a', 'type_id' => 'simple', 'attribute_set_id' => '4']],
            'attributes' => [10 => array_fill_keys(array_merge([73], $ids), [0 => 'a'])],
            'specialDates' => [10 => ['from' => [0 => '2026-11-12 00:00:00']]],
        ];
        $this->reader = $this->createMock(ProductStateReader::class);
        $this->reader->method('getAttributeIdsByType')->willReturn(['varchar' => [73]]);
        $this->reader->method('getAttributeIds')->willReturnCallback(static function (array $codes) use ($ids): array {
            return array_values(array_intersect_key($ids, array_flip($codes)));
        });
        $this->reader->method('read')->willReturnCallback(static function () use (&$state): array {
            return $state;
        });
        $filter = $this->filter([], ['shipping' => $provider]);
        $first = $filter->filter([1 => [10]])[1];
        $this->assertSame([10], $first['moved_for_parents'], 'Nothing stored');
        $this->stored[1] = $first['hashes'];
        $this->assertSame([], $filter->filter([1 => [10]], [1 => [10]])[1]['moved_for_parents'], 'Only forced');

        $this->specialPriceApplies = !empty($change['special']);
        unset($change['special']);
        $state = array_replace_recursive($state, $change);
        $result = $filter->filter([1 => [10]])[1];

        $this->assertSame([10], $result['moved']);
        $this->assertSame($forParents ? [10] : [], $result['moved_for_parents']);
        // Sent before the second part existed, taken by a push that failed, or forgotten: not known, so it counts.
        foreach ([str_repeat('0', 64), 'sending:' . str_repeat('a', 56), 'unknown:' . str_repeat('a', 32)] as $value) {
            $this->stored[1] = [10 => $value];
            $this->assertSame([10], $filter->filter([1 => [10]])[1]['moved_for_parents']);
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function childChanges(): array
    {
        $attribute = static function (int $id, int $storeId = 0): array {
            return ['attributes' => [10 => [$id => [$storeId => 'b']]]];
        };

        return [
            'name' => [$attribute(73), false],
            'sku' => [['entity' => [10 => ['sku' => 'b']]], false],
            'categories' => [['categories' => [10 => ['5']], 'categoryIndex' => [10 => [1 => ['5']]]], false],
            'price' => [$attribute(77), true],
            'price of the store view' => [$attribute(77, 1), true],
            'special price' => [$attribute(78), true],
            'tax class' => [$attribute(132), true],
            'status' => [$attribute(97), true],
            'an attribute the price calculator names' => [$attribute(80), true],
            'special price starts' => [['special' => true], true],
            'catalog rule price' => [['rules' => [10 => [1 => ['2026-11-11' => '9.00']]]], true],
            'stock' => [['stock' => [10 => ['0|1']]], true],
            'website' => [['websites' => [10 => ['1']]], true],
            'type' => [['entity' => [10 => ['type_id' => 'virtual']]], true],
        ];
    }

    public function testProviderAttributesAreAlsoHashedAtDefaultScope(): void
    {
        $provider = $this->createMock(ProductHashAttributeProviderInterface::class);
        $provider->method('getAttributeCodes')->willReturn(['weight', 'tax_class_id']);
        $this->reader = $this->createMock(ProductStateReader::class);
        $this->reader->method('getAttributeIdsByType')->willReturn([]);
        $this->reader->method('read')->willReturn([]);
        $this->reader->method('getAttributeIds')->willReturnCallback(static function (array $codes): array {
            return $codes === ['weight', 'tax_class_id'] ? [80, 132] : [];
        });

        $defaultScopeIds = [];
        $hasher = $this->createMock(ProductStateHasher::class);
        $hasher->method('hash')->willReturnCallback(
            function (array $state, int $productId, int $storeId, int $websiteId, string $date, array $ids) use (&$defaultScopeIds): string {
                $defaultScopeIds = $ids;
                return 'h';
            }
        );

        $this->filter(['name' => 'name'], ['shipping' => $provider], $hasher)->filter([1 => [10]]);

        $this->assertSame([80, 132], $defaultScopeIds);
    }

    public function testWithoutProvidersNothingIsHashedAtDefaultScope(): void
    {
        $hasher = $this->createMock(ProductStateHasher::class);
        $hasher->expects($this->once())->method('hash')
            ->with($this->anything(), 10, 1, 1, '2026-11-11', [], 0, null)->willReturn('h');

        $this->filter(['name' => 'name'], [], $hasher)->filter([1 => [10]]);
    }

    public function testAProviderOfTheWrongTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->filter([], ['bad' => new \stdClass()]);
    }

    public function testAStoredValueIsComparedByItsHashOnly(): void
    {
        $this->catalog = [10 => ['sku' => 'a'], 11 => ['sku' => 'b'], 12 => ['sku' => 'c']];
        $filter = $this->filter();
        $hashes = $filter->filter([1 => [10, 11, 12]])[1]['hashes'];
        $before = (new ProductStateHasher())->hash(
            ['entity' => $this->catalog, 'specialActive' => []],
            10,
            1,
            1,
            '2026-11-11'
        );
        // As stored before this version, as stored now, and claimed by a push.
        $this->stored[1] = [
            10 => $before,
            11 => $hashes[11] . 'ffffffffffffffff',
            12 => 'sending:' . str_repeat('a', 32),
        ];

        $result = $filter->filter([1 => [10, 11, 12]], [1 => [10]])[1];

        $this->assertSame([10, 12], $result['changed']);
        $this->assertSame([12], $result['moved']);
        $this->assertSame([10 => $this->stored[1][10], 12 => $this->stored[1][12]], $result['stored']);
    }

    /**
     * What the SQL does on a real database is in the integration tests (SyncStateTest).
     */
    public function testAClaimIsNewEveryTimeAndOnlyStoreWithThatClaimWritesAHash(): void
    {
        $this->connection->method('quote')->willReturnCallback(static function (string $value): string {
            return "'$value'";
        });
        $claimed = [];
        $this->connection->method('insertOnDuplicate')->willReturnCallback(
            static function (string $table, array $rows, array $fields) use (&$claimed): int {
                $claimed[] = [$rows, (string)$fields['hash']];
                return 1;
            }
        );
        $stored = [];
        $this->connection->method('update')->willReturnCallback(
            static function (string $table, array $set, array $where) use (&$stored): int {
                $stored[] = [(string)$set['hash'], $where];
                return 1;
            }
        );
        $filter = $this->filter();

        $claim = $filter->claim([10 => 'read', 11 => null], [10 => str_repeat('g', 48), 11 => str_repeat('h', 48)], 7);
        $this->assertNotSame($claim, $filter->claim([10 => 'read'], [10 => 'x'], 7));
        $this->assertSame(['store_id' => 7, 'product_id' => 10, 'hash' => $claim . str_repeat('g', 24)], $claimed[0][0][0]);
        $this->assertStringStartsWith(
            "IF(hash = CASE product_id WHEN 10 THEN 'read' END, VALUES(hash), 'unknown:",
            $claimed[0][1]
        );

        $filter->store([10 => str_repeat('g', 48)], 7, $claim);
        $this->assertMatchesRegularExpression(
            "/^IF\(LEFT\(hash, 40\) = '$claim', CASE product_id WHEN 10 THEN 'g{48}[0-9a-f]{16}' END, 'unknown:[0-9a-f]{32}'\)$/",
            $stored[0][0]
        );
        $this->assertSame(['store_id = ?' => 7, 'product_id IN (?)' => [10]], $stored[0][1]);
    }

    /**
     * A product changed by a direct database edit, read by BradSearch and changed back has the hash that is stored.
     */
    public function testAProductBradSearchReadsInAnotherStateThanItsHashSaysIsForgotten(): void
    {
        $this->catalog = [10 => ['sku' => 'a'], 11 => ['sku' => 'b'], 12 => ['sku' => 'c'], 13 => ['sku' => 'd'],
            14 => ['sku' => 'e'], 15 => ['sku' => 'f']];
        $filter = $this->filter();
        $hashes = $filter->filter([1 => [10, 11]])[1]['hashes'];
        $this->stored[1] = [
            10 => $hashes[10],
            11 => 'sending:' . str_repeat('a', 32) . substr($hashes[11], 0, 24),
            12 => str_repeat('0', 64),
            13 => 'sending:' . str_repeat('a', 32) . str_repeat('0', 24),
            14 => 'unknown:' . str_repeat('a', 32),
        ];
        $this->connection->expects($this->once())->method('update')->with(
            'bradsearch_product_state',
            $this->callback(static function (array $set): bool {
                return strpos($set['hash'], 'unknown:') === 0;
            }),
            [
                'store_id = ?' => 1,
                'product_id IN (?)' => [12, 13],
                'hash IN (?)' => [$this->stored[1][12], $this->stored[1][13]],
            ]
        );

        $filter->forgetIfOther([10, 11, 12, 13, 14, 15], 1);
    }

    public function testOnlyTheHashThatWasReadIsDropped(): void
    {
        $this->connection->expects($this->once())->method('delete')->with('bradsearch_product_state', [
            'store_id = ?' => 7,
            'product_id IN (?)' => [10, 11],
            'hash IN (?)' => ['a', 'b'],
        ]);

        $this->filter()->drop([10 => 'a', 11 => 'b'], 7);
    }

    public function testNothingToClaimOrStoreWritesNothing(): void
    {
        $this->connection->expects($this->never())->method('insertOnDuplicate');
        $this->connection->expects($this->never())->method('update');

        $this->filter()->store([], 7, $this->filter()->claim([], [], 7));
    }

    public function testTheHashVersionFollowsTheProviders(): void
    {
        $provider = $this->createMock(ProductHashAttributeProviderInterface::class);

        $this->assertSame($this->filter()->hashVersion(), $this->filter()->hashVersion());
        $this->assertNotSame($this->filter()->hashVersion(), $this->filter([], ['shipping' => $provider])->hashVersion());
    }

    /**
     * Verkter's prices can come from the special price of the website's default store view.
     */
    public function testProviderAttributesAreAlsoHashedAtTheWebsitesDefaultStoreView(): void
    {
        $provider = $this->createMock(ProductHashAttributeProviderInterface::class);
        $provider->method('getAttributeCodes')->willReturn(['special_price']);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturnCallback(function (int $storeId): Store {
            $default = $this->createMock(Store::class);
            $default->method('getId')->willReturn(4);
            $website = $this->createMock(Website::class);
            $website->method('getDefaultStore')->willReturn($default);
            $store = $this->createMock(Store::class);
            $store->method('getWebsiteId')->willReturn(1);
            $store->method('getWebsite')->willReturn($website);
            return $store;
        });
        $value = 'a';
        $this->reader = $this->createMock(ProductStateReader::class);
        $this->reader->method('getAttributeIdsByType')->willReturn([]);
        $this->reader->method('getAttributeIds')->willReturn([78]);
        $this->reader->method('read')->willReturnCallback(static function (array $ids, array $storeIds) use (&$value): array {
            return ['attributes' => [10 => [78 => in_array(4, $storeIds, true) ? [4 => $value] : []]]];
        });
        $filter = $this->filter([], ['prices' => $provider]);
        $this->stored[1] = $filter->filter([1 => [10]])[1]['hashes'];
        $this->assertSame([], $filter->filter([1 => [10]])[1]['changed']);

        $value = 'b';
        $this->assertSame([10], $filter->filter([1 => [10]])[1]['changed']);
    }

    /**
     * @param array<string, string> $codes
     * @param array<string, object> $providers
     * @param ProductStateHasher|null $hasher
     * @return ChangeFilter
     */
    private function filter(array $codes = [], array $providers = [], ?ProductStateHasher $hasher = null): ChangeFilter
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new ChangeFilter(
            $resource,
            $this->reader,
            $hasher ?? new ProductStateHasher(),
            $this->storeManager,
            $this->timezone,
            $codes,
            $providers
        );
    }
}
