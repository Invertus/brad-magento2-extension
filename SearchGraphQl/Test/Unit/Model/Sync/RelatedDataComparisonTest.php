<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\RelatedDataComparison;
use BradSearch\SearchGraphQl\Model\Sync\RelatedDataReader;
use BradSearch\SearchGraphQl\Model\Sync\RelatedFingerprints;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RelatedDataComparisonTest extends TestCase
{
    /** @var RelatedDataReader&MockObject */
    private $reader;

    /** @var array<string, array<int, string>> type => id => hash now; a product's rows are the type "product" */
    private array $now;

    /** @var array<string, array<int, string>> type => id => hash the check last handled */
    private array $stored;

    /** @var int[] */
    private array $marked = [];

    protected function setUp(): void
    {
        $this->now = [
            'product' => [10 => 'a', 11 => 'b', 20 => 'c'],
            'category' => [3 => 'name'],
            'option' => [7 => 'red'],
            'attribute' => [73 => 'label'],
        ];
        $this->stored = $this->now;
        $this->reader = $this->createMock(RelatedDataReader::class);
        $this->reader->method('productRows')->willReturnCallback(function (array $ids, array $storeIds): array {
            return array_fill_keys($storeIds, array_intersect_key($this->now['product'], array_flip($ids)));
        });
        // 10 shows every name, 11 none.
        $this->reader->method('shownBy')->willReturnCallback(static function (string $type): ?array {
            return $type === 'attribute' ? null : [$type === 'category' ? 3 : 7];
        });
        $this->reader->method('names')->willReturnCallback(
            function (string $type, int $storeId, ?array $ids = null): array {
                return $ids === null ? $this->now[$type] : array_intersect_key($this->now[$type], array_flip($ids));
            }
        );
        $this->reader->method('productsUsing')->willReturnCallback(static function (string $type, array $ids): array {
            return $ids === [] ? [] : [10];
        });
    }

    public function testNothingIsMarkedWhenEverythingIsWhatTheCheckHandled(): void
    {
        $this->mark();

        $this->assertSame([], $this->marked);
    }

    /**
     * @dataProvider names
     */
    public function testAProductReadWithAnotherNameIsMarked(string $type, int $id): void
    {
        $this->now[$type][$id] = 'wrong';
        $this->mark();
        $this->assertSame([10], $this->marked, 'renamed');

        $this->marked = [];
        unset($this->now[$type][$id]);
        $this->mark();
        $this->assertSame([10], $this->marked, 'gone');

        // The check holds it until someone accepts it, or it comes back and is a change.
        $this->marked = [];
        $this->stored[$type][$id] = 'held';
        $this->mark();
        $this->assertSame([], $this->marked, 'gone and held');
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function names(): array
    {
        return ['category' => ['category', 3], 'option' => ['option', 7], 'attribute' => ['attribute', 73]];
    }

    public function testAProductOrChildReadWithOtherRowsIsMarkedOnce(): void
    {
        $this->now['product'] = [11 => 'other', 20 => 'other'] + $this->now['product'];
        $this->mark();
        $this->assertSame([11, 20], $this->marked);

        $this->marked = [];
        $this->stored['product'][11] = 'read';
        $this->mark();
        $this->assertSame([20], $this->marked);
    }

    public function testEveryProductReadWithAnotherSettingIsMarked(): void
    {
        $this->stored['product'][11] = 'read';

        $this->mark(true);

        $this->assertSame([10], $this->marked);
    }

    public function testSettingsDifferWhenOneIsNotWhatTheCheckHandled(): void
    {
        $settings = $this->createMock(StoreWideSettings::class);
        $settings->method('current')->with(1)->willReturn(['tax' => 'x']);
        $settings->method('changed')->with(1, ['tax' => 'x'])->willReturnOnConsecutiveCalls(['tax'], []);
        $comparison = $this->comparison($settings);

        $this->assertTrue($comparison->settingsDiffer(1));
        $this->assertFalse($comparison->settingsDiffer(1));
    }

    private function mark(bool $all = false): void
    {
        $this->comparison($this->createMock(StoreWideSettings::class))->markIfOther(1, [10, 11], [20], $all);
    }

    private function comparison(StoreWideSettings $settings): RelatedDataComparison
    {
        $fingerprints = $this->createMock(RelatedFingerprints::class);
        $fingerprints->method('stored')->willReturnCallback(
            function (int $storeId, string $type, ?array $ids = null): array {
                return $ids === null ? $this->stored[$type] : array_intersect_key($this->stored[$type], array_flip($ids));
            }
        );
        $fingerprints->method('markRead')->willReturnCallback(function (int $storeId, array $ids): void {
            $this->marked = array_merge($this->marked, $ids);
        });

        return new RelatedDataComparison($this->reader, $fingerprints, $settings);
    }
}
