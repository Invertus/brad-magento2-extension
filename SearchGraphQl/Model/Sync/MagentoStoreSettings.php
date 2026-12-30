<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use BradSearch\SearchGraphQl\Api\StoreWideSettingsProviderInterface;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Calculation;

/**
 * Magento's own settings behind every product bradProducts returns: tax and currency rates, the parts of a
 * product and an image URL, the locale values are formatted in and which products are listed.
 *
 * Of the tax and currency tables only the rates this store view calculates with count, so a rate of another
 * country or currency does not send the whole catalog. Magento works them out itself, from the shipping origin,
 * the default address, the customer groups' tax classes and the rules.
 */
class MagentoStoreSettings implements StoreWideSettingsProviderInterface
{
    private const CONFIG_PATHS = [
        'general/country/default',
        'tax/classes/default_product_tax_class',
        'tax/classes/default_customer_tax_class',
        'tax/calculation/algorithm',
        'tax/calculation/based_on',
        'tax/calculation/price_includes_tax',
        'tax/calculation/cross_border_trade_enabled',
        'tax/calculation/discount_tax',
        'tax/defaults/country',
        'tax/defaults/region',
        'tax/defaults/postcode',
        'tax/display/type',
        'currency/options/base',
        'currency/options/default',
        'currency/options/customsymbol',
        'catalog/price/scope',
        'tax/weee/enable',
        'tax/weee/display_list',
        'tax/weee/display',
        'tax/weee/apply_vat',
        'web/unsecure/base_url',
        'web/unsecure/base_link_url',
        'web/unsecure/base_media_url',
        'web/secure/base_url',
        'web/secure/base_link_url',
        'web/secure/base_media_url',
        'web/secure/use_in_frontend',
        'web/url/use_store',
        'web/seo/use_rewrites',
        'catalog/seo/product_url_suffix',
        'catalog/seo/product_use_categories',
        'catalog/placeholder/image_placeholder',
        'mm_pwa_theme/general/url',
        'general/locale/code',
        'general/locale/timezone',
        'cataloginventory/options/show_out_of_stock',
    ];

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var Calculation
     */
    private Calculation $taxCalculation;

    /**
     * @var GroupManagementInterface
     */
    private GroupManagementInterface $customerGroups;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     * @param Calculation $taxCalculation
     * @param GroupManagementInterface $customerGroups
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ResourceConnection $resource,
        StoreManagerInterface $storeManager,
        Calculation $taxCalculation,
        GroupManagementInterface $customerGroups
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->resource = $resource;
        $this->storeManager = $storeManager;
        $this->taxCalculation = $taxCalculation;
        $this->customerGroups = $customerGroups;
    }

    /**
     * @inheritdoc
     */
    public function getSettings(int $storeId): array
    {
        $settings = [];
        foreach (self::CONFIG_PATHS as $path) {
            $settings[$path] = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        }

        // A PWA URL shared with the website's default store view is built from that view's base URL, see FullUrl.
        /** @var Store $store */
        $store = $this->storeManager->getStore($storeId);
        $settings['store_code'] = $store->getCode();
        $defaultStore = $store->getWebsite()->getDefaultStore();
        if ($defaultStore) {
            foreach (['mm_pwa_theme/general/url', 'web/unsecure/base_url', 'web/secure/base_url'] as $path) {
                $settings['default store ' . $path] = $this->scopeConfig->getValue(
                    $path,
                    ScopeInterface::SCOPE_STORE,
                    $defaultStore->getId()
                );
            }
        }

        $settings['tax'] = $this->taxRates($storeId);
        $base = (string)$store->getBaseCurrencyCode();
        $display = (string)$store->getDefaultCurrencyCode();
        $settings['currency'] = [$base, $display, $base === $display ? null : $this->currencyRate($base, $display)];

        return $settings;
    }

    /**
     * @param int $storeId
     * @return array<string, array{name: string, rates: float[]}> Product tax class => what it is called and the
     *         rates a guest pays and the price includes
     */
    private function taxRates(int $storeId): array
    {
        $guest = $this->taxCalculation->getRateRequest(null, null, null, $storeId);
        // The default group's class is set here: the calculation keeps the first store view's for all of them.
        /** @psalm-suppress InvalidArgument Magento's own callers pass false too */
        $origin = $this->taxCalculation->getRateRequest(false, false, false, $storeId)
            ->setCustomerClassId($this->customerGroups->getDefaultGroup($storeId)->getTaxClassId());

        $connection = $this->resource->getConnection();
        $classes = $connection->fetchPairs(
            $connection->select()
                ->from($this->resource->getTableName('tax_class'), ['class_id', 'class_name'])
                ->where('class_type = ?', 'PRODUCT')
                ->order('class_id')
        );
        $rates = [];
        foreach ($classes as $classId => $name) {
            $rates['class ' . $classId] = ['name' => (string)$name, 'rates' => [
                (float)$this->taxCalculation->getRate($guest->setProductClassId($classId)),
                (float)$this->taxCalculation->getRate($origin->setProductClassId($classId)),
            ]];
        }

        return $rates;
    }

    /**
     * @param string $from
     * @param string $to
     * @return string|null Null without one
     */
    private function currencyRate(string $from, string $to): ?string
    {
        $connection = $this->resource->getConnection();
        $rate = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('directory_currency_rate'), ['rate'])
                ->where('currency_from = ?', $from)
                ->where('currency_to = ?', $to)
        );

        return $rate === false ? null : (string)$rate;
    }
}
