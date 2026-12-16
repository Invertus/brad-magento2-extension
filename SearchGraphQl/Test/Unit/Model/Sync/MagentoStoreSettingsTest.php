<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\MagentoStoreSettings;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Magento\Tax\Model\Calculation;
use PHPUnit\Framework\TestCase;

class MagentoStoreSettingsTest extends TestCase
{
    /** @var array<string, string> "store path" => value */
    private array $config = [];

    /** @var array<string, float> "country|customer class|product class" => percent */
    private array $rates = ['LV|3|2' => 21.0, 'LT|5|2' => 21.0];

    private string $guestCountry = 'LV';

    private string $originCountry = 'LT';

    private int $defaultGroupClass = 5;

    private string $displayCurrency = 'EUR';

    /** @var string|false */
    private $currencyRate = '11.5';

    /** @var string[] */
    private array $classes = [2 => 'Taxable Goods'];

    public function testEqualWhileNothingChanges(): void
    {
        $this->assertSame($this->settings(), $this->settings());
    }

    /**
     * @dataProvider paths
     */
    public function testASettingOfTheStoreViewCounts(string $path): void
    {
        $before = $this->settings();
        $this->config["1 $path"] = 'changed';

        $this->assertNotSame($before, $this->settings());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paths(): array
    {
        $paths = [
            'general/country/default', 'tax/classes/default_product_tax_class', 'tax/calculation/algorithm',
            'tax/calculation/based_on', 'tax/calculation/price_includes_tax', 'tax/display/type',
            'tax/calculation/cross_border_trade_enabled', 'currency/options/default', 'catalog/price/scope',
            'tax/weee/enable', 'tax/weee/display_list', 'tax/weee/display', 'tax/weee/apply_vat',
            'web/secure/base_url', 'web/secure/base_media_url', 'web/seo/use_rewrites',
            'catalog/seo/product_url_suffix', 'mm_pwa_theme/general/url', 'general/locale/code',
            'cataloginventory/options/show_out_of_stock',
        ];

        return array_combine($paths, array_map(static function (string $path): array {
            return [$path];
        }, $paths));
    }

    public function testASettingOfAnotherStoreViewDoesNotCount(): void
    {
        $before = $this->settings();
        $this->config['9 tax/display/type'] = '3';
        $this->assertSame($before, $this->settings());

        // But the website's default one gives the base URL of a shared PWA.
        $this->config['4 web/secure/base_url'] = 'https://other.example';
        $this->assertNotSame($before, $this->settings());
    }

    public function testARateTheStoreViewDoesNotCalculateWithDoesNotCount(): void
    {
        $before = $this->settings();
        $this->rates['PL|3|2'] = 23.0;

        $this->assertSame($before, $this->settings());
    }

    /**
     * @dataProvider taxChanges
     * @param callable $change
     */
    public function testEveryInputOfTheTaxTheStoreViewCalculatesCounts(callable $change): void
    {
        $this->rates += ['LV|5|2' => 5.0, 'LT|3|2' => 5.0, 'EE|3|2' => 24.0, 'EE|5|2' => 24.0];
        $before = $this->settings();
        $change->call($this);

        $this->assertNotSame($before, $this->settings());
    }

    /**
     * @return array<string, array{0: \Closure}>
     */
    public static function taxChanges(): array
    {
        return [
            'the rate a guest pays' => [function (): void {
                $this->rates['LV|3|2'] = 22.0;
            }],
            'the rate the price includes' => [function (): void {
                $this->rates['LT|5|2'] = 22.0;
            }],
            'the default address' => [function (): void {
                $this->guestCountry = 'EE';
            }],
            'the shipping origin' => [function (): void {
                $this->originCountry = 'EE';
            }],
            "the default group's tax class, or another default group" => [function (): void {
                $this->defaultGroupClass = 3;
            }],
            'the name of a product tax class' => [function (): void {
                $this->classes[2] = 'Goods';
            }],
        ];
    }

    public function testOnlyTheRateOfTheStoreViewsOwnCurrencyCounts(): void
    {
        $before = $this->settings();
        $this->currencyRate = '12.0';
        $this->assertSame($before, $this->settings(), 'base and display currency are the same');

        $this->displayCurrency = 'SEK';
        $sek = $this->settings();
        $this->assertNotSame($before, $sek);
        $this->currencyRate = '11.5';
        $this->assertNotSame($sek, $this->settings());
        $this->currencyRate = false;
        $this->assertSame(['EUR', 'SEK', null], $this->settings()['currency']);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(function (string $path, string $scope, int $storeId): ?string {
            return $this->config["$storeId $path"] ?? null;
        });
        $select = $this->createMock(Select::class);
        $select->method($this->anything())->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn($this->classes);
        $connection->method('fetchOne')->willReturn($this->currencyRate);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);

        $default = $this->createMock(Store::class);
        $default->method('getId')->willReturn(4);
        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn($default);
        $store = $this->createMock(Store::class);
        $store->method('getWebsite')->willReturn($website);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $store->method('getDefaultCurrencyCode')->willReturn($this->displayCurrency);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(1)->willReturn($store);

        // As Magento's: a guest at the default address, and the origin with a customer class it keeps from
        // whichever store view asked first (here a wrong one).
        $calculation = $this->createMock(Calculation::class);
        $calculation->method('getRateRequest')->willReturnCallback(
            function ($shipping, $billing, $class, int $storeId): DataObject {
                $this->assertSame(1, $storeId);
                return $shipping === false
                    ? new DataObject(['country_id' => $this->originCountry, 'customer_class_id' => 99])
                    : new DataObject(['country_id' => $this->guestCountry, 'customer_class_id' => 3]);
            }
        );
        $calculation->method('getRate')->willReturnCallback(function (DataObject $request): float {
            return $this->rates[implode('|', [
                $request->getData('country_id'),
                $request->getData('customer_class_id'),
                $request->getData('product_class_id'),
            ])] ?? 0.0;
        });
        $group = $this->createMock(GroupInterface::class);
        $group->method('getTaxClassId')->willReturn($this->defaultGroupClass);
        $groups = $this->createMock(GroupManagementInterface::class);
        $groups->method('getDefaultGroup')->with(1)->willReturn($group);

        return (new MagentoStoreSettings($config, $resource, $storeManager, $calculation, $groups))->getSettings(1);
    }
}
