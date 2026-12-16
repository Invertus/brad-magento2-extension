<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckBaselines;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckStores;
use BradSearch\SearchGraphQl\Model\Sync\WebhookNotifier;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class CatalogCheckStoresTest extends TestCase
{
    /** @var array<int, array{0: bool, 1: string|null}> store id => sync enabled, mode */
    private const STORES = [
        1 => [true, 'send'],
        2 => [true, 'report'],
        3 => [true, 'off'],
        4 => [true, null],
        5 => [false, 'send'],
        6 => [true, 'send'],
    ];

    public function testAStoreViewTakesPartOnlyWithItsSyncOnAndItsOwnMode(): void
    {
        $this->assertSame([1, 6], array_values($this->stores()->inMode('send')));
        $this->assertSame([2], array_values($this->stores()->inMode('report')));
        $this->assertSame([1, 2, 3, 4, 6], array_values($this->stores()->syncEnabled()));
    }

    public function testAStoreViewWithoutABaselineDoesNotSend(): void
    {
        $this->assertSame([6], $this->stores()->sending());
    }

    public function testTheCheckIsOffUntilSomeoneTurnsItOn(): void
    {
        $config = simplexml_load_file(__DIR__ . '/../../../../etc/config.xml');

        $this->assertSame('off', (string)$config->default->bradsearch_search->sync->catalog_check);
    }

    /**
     * The check takes minutes: in the default group it would hold up the every-minute sync.
     */
    public function testBothJobsRunInACronGroupAndAProcessOfTheirOwn(): void
    {
        $etc = __DIR__ . '/../../../../etc/';
        $jobs = [];
        foreach (simplexml_load_file($etc . 'crontab.xml')->group as $group) {
            foreach ($group->job as $job) {
                $jobs[(string)$group['id']][] = (string)$job['name'];
            }
        }

        $this->assertSame(
            ['bradsearch_check_catalog', 'bradsearch_send_checked_products'],
            $jobs['bradsearch_catalog_check']
        );
        $group = simplexml_load_file($etc . 'cron_groups.xml')->group;
        $this->assertSame('bradsearch_catalog_check', (string)$group['id']);
        $this->assertSame('1', (string)$group->use_separate_process);
    }

    private function stores(): CatalogCheckStores
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(array_map(function (int $id): StoreInterface {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            return $store;
        }, array_keys(self::STORES)));
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static function (string $path, string $scope, int $storeId) {
            return [$path, $scope] === ['bradsearch_search/sync/catalog_check', 'store']
                ? self::STORES[$storeId][1]
                : 'send';
        });
        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->method('isSyncEnabled')->willReturnCallback(static function (int $storeId): bool {
            return self::STORES[$storeId][0];
        });
        $baselines = $this->createMock(CatalogCheckBaselines::class);
        $baselines->method('isDone')->willReturnCallback(static function (int $storeId): bool {
            return $storeId === 6;
        });

        return new CatalogCheckStores($storeManager, $config, $notifier, $baselines);
    }
}
