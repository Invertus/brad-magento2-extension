<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Api;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * BradSearch API HTTP Client
 *
 * Handles HTTP communication with BradSearch API.
 * Reads configuration for API URL and token.
 */
class Client
{
    private const CONFIG_PATH_API_URL = 'bradsearch_search/general/api_url';
    private const CONFIG_PATH_FACETS_API_URL = 'bradsearch_search/general/facets_api_url';
    private const CONFIG_PATH_API_KEY = 'bradsearch_search/general/api_key';

    private const EXCLUDED_FILTERS = ['show_out_of_stock', 'category_id', 'category_uid'];

    /**
     * Key under which search() returns the engine's request correlation id (from its response header)
     */
    public const RESPONSE_CORRELATION_ID = 'correlation_id';

    private const CORRELATION_ID_HEADER = 'X-Request-Correlation-ID';

    private const PACKAGE_NAME = 'bradsearch/magento-extension';
    private const USER_AGENT_PRODUCT = 'BradSearch-Magento2';

    /**
     * @var Curl
     */
    private Curl $curl;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var CircuitBreaker
     */
    private CircuitBreaker $circuitBreaker;

    /**
     * @param Curl $curl
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param CircuitBreaker $circuitBreaker
     */
    public function __construct(
        Curl $curl,
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        CircuitBreaker $circuitBreaker
    ) {
        $this->curl = $curl;
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
        $this->circuitBreaker = $circuitBreaker;
    }

    /**
     * Search products via BradSearch API
     *
     * @param string $searchTerm
     * @param int $pageSize
     * @param int $currentPage
     * @param array $filters
     * @param array $sort
     * @return array
     * @throws \Exception
     */
    public function search(string $searchTerm, int $pageSize = 18, int $currentPage = 1, array $filters = [], array $sort = []): array
    {
        $storeId = $this->getStoreId();
        $apiUrl = $this->getApiUrl($storeId);
        $token = $this->getApiToken($storeId);

        if (empty($apiUrl) || empty($token)) {
            throw new \Exception('BradSearch API URL or token not configured');
        }

        $isV2 = $this->isV2Api($apiUrl);
        $params = $this->buildRequestParams($searchTerm, $token, $pageSize, $currentPage, $filters, $sort, $isV2);
        $url = $apiUrl . '?' . http_build_query($params);

        $this->logger->debug('Making API request', [
            'url' => $apiUrl,
            'search_term' => $searchTerm,
            'page_size' => $pageSize,
            'current_page' => $currentPage,
        ]);

        $this->setupCurl();
        $statusCode = $this->get($apiUrl, $token, $url);
        $body = $this->curl->getBody();

        $this->logger->debug('API response received', [
            'status_code' => $statusCode,
            'body_length' => strlen($body),
        ]);

        if ($statusCode !== 200) {
            throw new \Exception("BradSearch API returned status code: $statusCode");
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to decode BradSearch API response: ' . json_last_error_msg());
        }

        $correlationId = $this->getResponseHeader(self::CORRELATION_ID_HEADER);
        if ($correlationId !== '' && is_array($data)) {
            $data[self::RESPONSE_CORRELATION_ID] = $correlationId;
        }

        return $data;
    }

    /**
     * Fetch facets/aggregations via BradSearch API
     *
     * @param string $searchTerm
     * @param array $filters Magento filter array (e.g., ['brand' => ['eq' => 'Nike']])
     * @return array
     * @throws \Exception
     */
    public function fetchFacets(string $searchTerm, array $filters = []): array
    {
        $storeId = $this->getStoreId();
        $apiUrl = $this->getFacetsApiUrl($storeId);
        $token = $this->getApiToken($storeId);

        if (empty($apiUrl) || empty($token)) {
            throw new \Exception('BradSearch Facets API URL or token not configured');
        }

        $isV2 = $this->isV2Api($apiUrl);
        $params = $this->buildFacetsRequestParams($searchTerm, $token, $filters, $isV2);
        $url = $apiUrl . '?' . http_build_query($params);

        $this->logger->debug('Making Facets API request', [
            'url' => $apiUrl,
            'search_term' => $searchTerm,
        ]);

        $this->setupCurl();
        $statusCode = $this->get($apiUrl, $token, $url);
        $body = $this->curl->getBody();

        $this->logger->debug('Facets API response received', [
            'status_code' => $statusCode,
            'body_length' => strlen($body),
        ]);

        if ($statusCode !== 200) {
            throw new \Exception("BradSearch Facets API returned status code: $statusCode");
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to decode BradSearch Facets API response: ' . json_last_error_msg());
        }

        return $data;
    }

    /**
     * Send the request unless the URL keeps failing, and tell the breaker how it went. A slow answer
     * is a success; a client error is the request's fault, not an outage.
     *
     * @param string $apiUrl
     * @param string $token
     * @param string $url
     * @return int HTTP status code
     * @throws \Exception
     */
    private function get(string $apiUrl, string $token, string $url): int
    {
        if (!$this->circuitBreaker->allows($apiUrl, $token)) {
            throw new \Exception('BradSearch API skipped after repeated failures');
        }

        try {
            $this->curl->get($url);
        } catch (\Exception $e) {
            $this->circuitBreaker->recordFailure($apiUrl, $token);
            throw $e;
        }

        $statusCode = (int)$this->curl->getStatus();
        if ($statusCode >= 500 || $statusCode === 429) {
            $this->circuitBreaker->recordFailure($apiUrl, $token);
        } else {
            $this->circuitBreaker->recordSuccess($apiUrl, $token);
        }

        return $statusCode;
    }

    /**
     * Build request parameters for facets API call
     *
     * @param string $searchTerm
     * @param string $token
     * @param array $filters
     * @param bool $isV2
     * @return array
     */
    private function buildFacetsRequestParams(string $searchTerm, string $token, array $filters, bool $isV2): array
    {
        $params = [
            'token' => $token,
            'q' => $searchTerm,
        ];

        if (empty($filters)) {
            return $params;
        }

        $this->appendFilterParams($params, $filters, $isV2);

        return $params;
    }

    /**
     * Build request parameters for API call
     *
     * @param string $searchTerm
     * @param string $token
     * @param int $pageSize
     * @param int $currentPage
     * @param array $filters
     * @param array $sort
     * @return array
     */
    private function buildRequestParams(
        string $searchTerm,
        string $token,
        int $pageSize,
        int $currentPage,
        array $filters = [],
        array $sort = [],
        bool $isV2 = false
    ): array {
        $offset = ($currentPage - 1) * $pageSize;

        $params = [
            'token' => $token,
            'q' => $searchTerm,
            'limit' => $pageSize,
            'offset' => $offset,
            'context.price.withTaxes' => 'true',
            'fields' => 'id',
        ];

        // Add sorting parameters
        // Input from GraphQL: ['price_lt' => 'ASC'] or ['name' => 'DESC']
        // Output for API: sortby=price&order=asc
        if (!empty($sort)) {
            $sortParams = $this->transformSortParams($sort);
            if ($sortParams !== null) {
                $params['sortby'] = $sortParams['sortby'];
                $params['order'] = $sortParams['order'];
            }
        }

        $this->appendFilterParams($params, $filters, $isV2);

        return $params;
    }

    /**
     * Detect whether the API URL uses v2 format
     *
     * @param string $apiUrl
     * @return bool
     */
    private function isV2Api(string $apiUrl): bool
    {
        return str_contains($apiUrl, '/v2/');
    }

    /**
     * Append filter parameters in v1 or v2 format
     *
     * V1: attributes[code][idx]=value, attributes[code][from]=X, attributes[code][to]=Y
     * V2: code[idx]=value, code_min=X, code_max=Y
     *
     * @param array &$params
     * @param array $filters Magento filter array
     * @param bool $isV2
     */
    private function appendFilterParams(array &$params, array $filters, bool $isV2): void
    {
        foreach ($filters as $attributeCode => $condition) {
            if (in_array($attributeCode, self::EXCLUDED_FILTERS, true)) {
                continue;
            }

            // Handle range filters (from/to)
            if (isset($condition['from']) || isset($condition['to'])) {
                if (isset($condition['from'])) {
                    $params[$isV2 ? "{$attributeCode}_min" : "attributes[$attributeCode][from]"] = $condition['from'];
                }
                if (isset($condition['to'])) {
                    $params[$isV2 ? "{$attributeCode}_max" : "attributes[$attributeCode][to]"] = $condition['to'];
                }
                continue;
            }

            // Handle eq/in filters
            $values = [];
            if (isset($condition['eq'])) {
                $values[] = $condition['eq'];
            } elseif (isset($condition['in'])) {
                $values = $condition['in'];
            }

            $keyPrefix = $isV2 ? $attributeCode : "attributes[$attributeCode]";
            foreach ($values as $index => $value) {
                $params["{$keyPrefix}[$index]"] = $value;
            }
        }
    }

    /**
     * Transform GraphQL sort parameters to BradSearch API format
     *
     * GraphQL format: ['price_lt' => 'ASC', 'name' => 'DESC']
     * API format: sortby=price&order=asc
     *
     * @param array $sort
     * @return array|null Returns ['sortby' => string, 'order' => string] or null if empty
     */
    private function transformSortParams(array $sort): ?array
    {
        if (empty($sort)) {
            return null;
        }

        // Map Magento attribute codes to BradSearch sort fields
        // Magento may use store-specific codes like 'price_lt' for Lithuanian price
        $attributeMap = [
            'price' => 'price',
            'name' => 'name',
            'position' => 'position',
            'relevance' => 'relevance',
        ];

        // Get the first sort field (primary sort)
        $attributeCode = array_key_first($sort);
        $direction = $sort[$attributeCode];

        // Normalize attribute code: remove store suffixes like '_lt', '_lv', '_ee'
        $normalizedCode = preg_replace('/_[a-z]{2}$/', '', $attributeCode);

        // Map to BradSearch field or use as-is
        $sortField = $attributeMap[$normalizedCode] ?? $normalizedCode;

        // Normalize direction to lowercase
        $sortOrder = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return [
            'sortby' => $sortField,
            'order' => $sortOrder,
        ];
    }

    /**
     * Setup curl client with headers
     *
     * @return void
     */
    private function setupCurl(): void
    {
        $locale = $this->getStoreLocale();

        $this->curl->addHeader('Accept', 'application/json');
        $this->curl->addHeader('Accept-Language', $locale);
        $this->curl->addHeader('User-Agent', $this->getUserAgent());
        $this->curl->setOption(CURLOPT_TIMEOUT, 10);
        $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, 2);
    }

    /**
     * Read a header of the last response; header names are case-insensitive
     *
     * @param string $name
     * @return string
     */
    private function getResponseHeader(string $name): string
    {
        $headers = $this->curl->getHeaders();
        if (!is_array($headers)) {
            return '';
        }

        foreach ($headers as $headerName => $value) {
            if (strcasecmp((string)$headerName, $name) === 0 && is_string($value)) {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * Identifies the module to the API and to edge bot filters
     *
     * @return string
     */
    private function getUserAgent(): string
    {
        $version = null;
        try {
            if (class_exists(\Composer\InstalledVersions::class)) {
                $version = \Composer\InstalledVersions::getPrettyVersion(self::PACKAGE_NAME);
            }
        } catch (\Throwable $e) {
            $version = null;
        }

        return self::USER_AGENT_PRODUCT . '/' . ltrim($version ?: 'dev', 'v');
    }

    /**
     * Get current store ID
     *
     * @return int
     */
    private function getStoreId(): int
    {
        try {
            return (int)$this->storeManager->getStore()->getId();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Get store locale
     *
     * @return string
     */
    private function getStoreLocale(): string
    {
        try {
            $storeId = $this->getStoreId();
            $locale = $this->scopeConfig->getValue(
                'general/locale/code',
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
            return $locale ?: 'en-US';
        } catch (\Exception $e) {
            return 'en-US';
        }
    }

    /**
     * Get API URL from configuration
     *
     * @param int $storeId
     * @return string|null
     */
    private function getApiUrl(int $storeId): ?string
    {
        return $this->scopeConfig->getValue(
            self::CONFIG_PATH_API_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Get Facets API URL from configuration
     *
     * @param int $storeId
     * @return string|null
     */
    private function getFacetsApiUrl(int $storeId): ?string
    {
        return $this->scopeConfig->getValue(
            self::CONFIG_PATH_FACETS_API_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Get API token from configuration
     *
     * @param int $storeId
     * @return string|null
     */
    private function getApiToken(int $storeId): ?string
    {
        return $this->scopeConfig->getValue(
            self::CONFIG_PATH_API_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

}
