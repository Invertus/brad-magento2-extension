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

/**
 * Magento's own settings behind every price: tax rates and rules, how tax is calculated and shown, and
 * currency rates.
 */
class MagentoPriceSettings implements StoreWideSettingsProviderInterface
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
        'catalog/price/scope',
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
     * @param ScopeConfigInterface $scopeConfig
     * @param ResourceConnection $resource
     */
    public function __construct(ScopeConfigInterface $scopeConfig, ResourceConnection $resource)
    {
        $this->scopeConfig = $scopeConfig;
        $this->resource = $resource;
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

        $connection = $this->resource->getConnection();
        foreach (self::TABLES as $table => $columns) {
            $settings[$table] = $connection->fetchAll(
                $connection->select()->from($this->resource->getTableName($table), $columns)->order($columns)
            );
        }

        return $settings;
    }
}
