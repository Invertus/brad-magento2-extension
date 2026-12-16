<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use BradSearch\SearchGraphQl\Api\StoreWideSettingsProviderInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Magento's own settings behind every product bradProducts returns: tax and currency rates, the parts of a
 * product and an image URL, the locale values are formatted in and which products are listed.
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

    private const TABLES = [
        'tax_calculation_rate' => [
            'tax_calculation_rate_id', 'tax_country_id', 'tax_region_id', 'tax_postcode',
            'rate', 'zip_is_range', 'zip_from', 'zip_to',
        ],
        'tax_calculation_rule' => ['tax_calculation_rule_id', 'priority', 'calculate_subtotal'],
        'tax_calculation' => [
            'tax_calculation_rate_id', 'tax_calculation_rule_id', 'customer_tax_class_id', 'product_tax_class_id',
        ],
        'directory_currency_rate' => ['currency_from', 'currency_to', 'rate'],
        'tax_class' => ['class_id', 'class_name'],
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
     * @param ScopeConfigInterface $scopeConfig
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ResourceConnection $resource,
        StoreManagerInterface $storeManager
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->resource = $resource;
        $this->storeManager = $storeManager;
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

        $connection = $this->resource->getConnection();
        foreach (self::TABLES as $table => $columns) {
            $settings[$table] = $connection->fetchAll(
                $connection->select()->from($this->resource->getTableName($table), $columns)->order($columns)
            );
        }

        return $settings;
    }
}
