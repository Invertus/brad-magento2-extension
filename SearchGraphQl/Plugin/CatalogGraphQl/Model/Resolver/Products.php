<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Plugin\CatalogGraphQl\Model\Resolver;

use BradSearch\SearchGraphQl\Model\MockData\AggregationsProvider;
use BradSearch\SearchGraphQl\Model\MockData\ProductsProvider;
use BradSearch\SearchGraphQl\Model\SearchTermFilter;
use BradSearch\SearchGraphQl\Model\SidebarFilters;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Plugin to intercept products GraphQL query and return BradSearch results
 *
 * When BradSearch is enabled and a ProductSearch operation is executed,
 * this plugin intercepts the products query and returns results from BradSearch API.
 *
 * Only intercepts the ProductSearch operation to avoid interfering with
 * category pages, filtered listings, or other product queries.
 */
class Products
{
    private const CONFIG_PATH_ENABLED = 'bradsearch_search/general/enabled';

    private const OPERATION_NAME_PRODUCT_SEARCH = 'ProductSearch';

    private const OPERATION_NAME_FILTER_SEARCH = 'getProductFiltersBySearch';

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var ProductsProvider
     */
    private ProductsProvider $productsProvider;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var SearchTermFilter
     */
    private SearchTermFilter $searchTermFilter;

    /**
     * @var AggregationsProvider
     */
    private AggregationsProvider $aggregationsProvider;

    /**
     * @var SidebarFilters
     */
    private SidebarFilters $sidebarFilters;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param ProductsProvider $productsProvider
     * @param LoggerInterface $logger
     * @param SearchTermFilter $searchTermFilter
     * @param AggregationsProvider $aggregationsProvider
     * @param SidebarFilters $sidebarFilters
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        ProductsProvider $productsProvider,
        LoggerInterface $logger,
        SearchTermFilter $searchTermFilter,
        AggregationsProvider $aggregationsProvider,
        SidebarFilters $sidebarFilters
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
        $this->productsProvider = $productsProvider;
        $this->logger = $logger;
        $this->searchTermFilter = $searchTermFilter;
        $this->aggregationsProvider = $aggregationsProvider;
        $this->sidebarFilters = $sidebarFilters;
    }

    /**
     * Intercept products query and return BradSearch results when applicable
     *
     * @param object $subject
     * @param callable $proceed
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array|null $value
     * @param array|null $args
     * @return array
     */
    public function aroundResolve(
        $subject,
        callable $proceed,
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ): array {
        $operationName = $this->getOperationName($info);
        $hasSearch = isset($args['search']) && !empty($args['search']);

        $this->logger->debug('BradSearch plugin invoked', [
            'operation' => $operationName,
            'has_search' => $hasSearch,
        ]);

        // Check if this is a search operation
        if (!$this->isSearchOperation($args, $info)) {
            $this->logger->debug('Not intercepting: not a search operation');
            return $proceed($field, $context, $info, $value, $args);
        }

        // Check if BradSearch is enabled
        $isEnabled = $this->isBradSearchEnabled();
        $this->logger->debug('BradSearch configuration check', ['enabled' => $isEnabled]);

        if (!$isEnabled) {
            $this->logger->debug('Not intercepting: BradSearch disabled');
            return $proceed($field, $context, $info, $value, $args);
        }

        $searchTerm = $args['search'] ?? '';

        if ($this->searchTermFilter->isJunk($searchTerm)) {
            $this->logger->debug('Skipping BradSearch: search term looks like a URL', [
                'search_term' => $searchTerm,
            ]);

            return $proceed($field, $context, $info, $value, $args);
        }

        // For filter/aggregation queries, return minimal result to bypass ElasticSuite. The facets are
        // fetched here: the Aggregations child resolver cannot fall back to the shop's own filters
        // from a minimal result.
        if ($this->isFilterSearchOperation($info)) {
            $this->logger->info('Intercepting filter search with minimal result', [
                'search_term' => $searchTerm,
            ]);

            $filters = $this->sidebarFilters->forBradSearch($args['filter'] ?? []);

            try {
                $aggregations = $this->aggregationsProvider->getAggregations($searchTerm, $filters);
            } catch (\Throwable $e) {
                return $this->fallBack($e, $searchTerm, $proceed, $field, $context, $info, $value, $args);
            }

            return [
                'bradsearch_aggregations' => $aggregations,
                'total_count' => 0,
                'items' => [],
                'page_info' => [
                    'total_pages' => 0,
                    'current_page' => 1,
                    'page_size' => 0,
                ],
                'search_result' => null,
                'layer_type' => 'search',
                'search_term' => $searchTerm,
                'filters' => $filters,
            ];
        }

        // Get search parameters for full product search
        $pageSize = (int)($args['pageSize'] ?? 18);
        $currentPage = (int)($args['currentPage'] ?? 1);
        $filters = $this->sidebarFilters->forBradSearch($args['filter'] ?? []);
        $sort = $args['sort'] ?? [];

        $this->logger->info('Intercepting search with BradSearch', [
            'search_term' => $searchTerm,
            'page_size' => $pageSize,
            'current_page' => $currentPage,
            'filters' => $filters,
            'sort' => $sort,
        ]);

        // Try BradSearch, fallback to default search on error
        try {
            $result = $this->productsProvider->getSearchResults($searchTerm, $pageSize, $currentPage, $filters, $sort);
            // Forward search_term and filters so the Aggregations child resolver can reuse them
            $result['search_term'] = $searchTerm;
            $result['filters'] = $filters;

            return $result;
        } catch (\Throwable $e) {
            // Fallback to default Magento/ElasticSuite search
            return $this->fallBack($e, $searchTerm, $proceed, $field, $context, $info, $value, $args);
        }
    }

    /**
     * Log why BradSearch did not answer and run the shop's own search, marked so its filters are its own
     * too. The shopper may hold a BradSearch filter value or a page number the shop does not have.
     *
     * @param \Throwable $e
     * @param string $searchTerm
     * @param callable $proceed
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array|null $value
     * @param array $args
     * @return array
     */
    private function fallBack(
        \Throwable $e,
        string $searchTerm,
        callable $proceed,
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value,
        array $args
    ): array {
        $this->logger->error('BradSearch API failed, falling back to default search', [
            'error' => $e->getMessage(),
            'search_term' => $searchTerm,
        ]);

        if (isset($args['filter'])) {
            $args['filter'] = $this->sidebarFilters->forShopSearch($args['filter']);
        }

        $page = (int)($args['currentPage'] ?? 1);
        try {
            $result = $proceed($field, $context, $info, $value, $args);
        } catch (GraphQlInputException $pageError) {
            if ($page <= 1) {
                throw $pageError;
            }
            $args['currentPage'] = 1;
            $result = $proceed($field, $context, $info, $value, $args);
        }

        // Past the end of the shop's results: show its last page. Magento throws, ElasticSuite returns no items.
        $lastPage = (int)($result['page_info']['total_pages'] ?? 0);
        if ($lastPage > 0 && $page > $lastPage && (int)$args['currentPage'] !== $lastPage) {
            $args['currentPage'] = $lastPage;
            $result = $proceed($field, $context, $info, $value, $args);
        }
        $result['bradsearch_fallback'] = true;

        return $result;
    }

    /**
     * Check if this is a search operation (ProductSearch or getProductFiltersBySearch)
     *
     * @param array|null $args
     * @param ResolveInfo $info
     * @return bool
     */
    private function isSearchOperation(?array $args, ResolveInfo $info): bool
    {
        if (!isset($args['search']) || empty($args['search'])) {
            return false;
        }

        return $this->isProductSearchOperation($info) || $this->isFilterSearchOperation($info);
    }

    /**
     * Check if the current GraphQL operation is "ProductSearch"
     *
     * @param ResolveInfo $info
     * @return bool
     */
    private function isProductSearchOperation(ResolveInfo $info): bool
    {
        if (isset($info->operation) &&
            $info->operation !== null &&
            isset($info->operation->name) &&
            $info->operation->name !== null &&
            isset($info->operation->name->value)) {

            $operationName = $info->operation->name->value;

            if (strcasecmp($operationName, self::OPERATION_NAME_PRODUCT_SEARCH) === 0) {
                return true;
            }
        }

        if (isset($_GET['operationName'])) {
            $operationName = $_GET['operationName'];

            if (strcasecmp($operationName, self::OPERATION_NAME_PRODUCT_SEARCH) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if BradSearch is enabled in configuration
     *
     * @return bool
     */
    private function isBradSearchEnabled(): bool
    {
        try {
            $storeId = $this->storeManager->getStore()->getId();
            return (bool)$this->scopeConfig->getValue(
                self::CONFIG_PATH_ENABLED,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if the current GraphQL operation is "getProductFiltersBySearch"
     *
     * @param ResolveInfo $info
     * @return bool
     */
    private function isFilterSearchOperation(ResolveInfo $info): bool
    {
        if (isset($info->operation) &&
            $info->operation !== null &&
            isset($info->operation->name) &&
            $info->operation->name !== null &&
            isset($info->operation->name->value)) {

            $operationName = $info->operation->name->value;

            if (strcasecmp($operationName, self::OPERATION_NAME_FILTER_SEARCH) === 0) {
                return true;
            }
        }

        if (isset($_GET['operationName'])) {
            $operationName = $_GET['operationName'];

            if (strcasecmp($operationName, self::OPERATION_NAME_FILTER_SEARCH) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the GraphQL operation name from ResolveInfo or $_GET fallback
     *
     * @param ResolveInfo $info
     * @return string
     */
    private function getOperationName(ResolveInfo $info): string
    {
        if (isset($info->operation->name->value)) {
            return $info->operation->name->value;
        }

        if (isset($_GET['operationName'])) {
            return $_GET['operationName'];
        }

        return 'unknown';
    }
}
