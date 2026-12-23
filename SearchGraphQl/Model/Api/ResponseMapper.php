<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Api;

use BradSearch\SearchGraphQl\Model\PopularityExtractor;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Website as ProductWebsite;
use Magento\CatalogGraphQl\Model\Resolver\Products\SearchResult;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Maps BradSearch API response to Magento GraphQL format
 *
 * Uses hybrid approach: BradSearch for search/ranking, Magento for product data.
 * This ensures compatibility with all custom resolvers (price_range, labels, etc.)
 */
class ResponseMapper
{
    private const AI_MATCH_VALUES = ['exact', 'close', 'none'];

    private const PRODUCT_AI_MATCH_VALUES = ['exact', 'close'];

    /**
     * @var ProductRepositoryInterface
     */
    private ProductRepositoryInterface $productRepository;

    /**
     * @var SearchCriteriaBuilder
     */
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var PopularityExtractor
     */
    private PopularityExtractor $popularityExtractor;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var ProductWebsite
     */
    private ProductWebsite $productWebsite;

    /**
     * @param ProductRepositoryInterface $productRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param LoggerInterface $logger
     * @param PopularityExtractor $popularityExtractor
     * @param StoreManagerInterface $storeManager
     * @param ProductWebsite $productWebsite
     */
    public function __construct(
        ProductRepositoryInterface $productRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        LoggerInterface $logger,
        PopularityExtractor $popularityExtractor,
        StoreManagerInterface $storeManager,
        ProductWebsite $productWebsite
    ) {
        $this->productRepository = $productRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->logger = $logger;
        $this->popularityExtractor = $popularityExtractor;
        $this->storeManager = $storeManager;
        $this->productWebsite = $productWebsite;
    }

    /**
     * Map API response to GraphQL products format
     *
     * @param array $apiResponse
     * @param int $pageSize
     * @param int $currentPage
     * @return array
     */
    public function map(array $apiResponse, int $pageSize, int $currentPage): array
    {
        $documents = $apiResponse['documents'] ?? [];
        $total = (int)($apiResponse['total'] ?? 0);
        $totalPages = $pageSize > 0 ? (int)ceil($total / $pageSize) : 0;

        // Extract product IDs from API response (preserve order)
        $productIds = $this->extractProductIds($documents);

        // Load real Magento products by IDs
        $magentoProducts = $this->loadProductsByIds($productIds);

        // Map to GraphQL format, preserving BradSearch order
        $items = $this->mapToGraphQlItems($documents, $magentoProducts);

        $searchResult = new SearchResult([
            'totalCount' => $total,
            'productsSearchResult' => $items,
            'searchAggregation' => null,
            'pageSize' => $pageSize,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
        ]);

        return [
            'total_count' => $total,
            'items' => $items,
            'page_info' => [
                'total_pages' => $totalPages,
                'current_page' => $currentPage,
                'page_size' => $pageSize,
            ],
            'search_result' => $searchResult,
            'layer_type' => 'search',
            'bradsearch_search' => $this->mapSearchTracking($apiResponse, $items),
        ];
    }

    /**
     * Build what the storefront sends with the results page's analytics events: the engine's
     * correlation id and, when the engine's AI search answered the query, ai_search {used, match}
     * plus the ai_match of each shown product. Null when the engine sent neither.
     *
     * @param array $apiResponse
     * @param array $items mapped GraphQL items (the products the page shows)
     * @return array|null
     */
    private function mapSearchTracking(array $apiResponse, array $items): ?array
    {
        $correlationId = (string)($apiResponse[Client::RESPONSE_CORRELATION_ID] ?? '');
        $aiSearch = $apiResponse['ai_search'] ?? null;
        $aiUsed = is_array($aiSearch)
            && ($aiSearch['used'] ?? null) === true
            && in_array($aiSearch['match'] ?? null, self::AI_MATCH_VALUES, true);

        if ($correlationId === '' && !$aiUsed) {
            return null;
        }

        $tracking = [
            'correlation_id' => $correlationId !== '' ? $correlationId : null,
            'ai_search' => null,
            'ai_matches' => [],
        ];

        if (!$aiUsed) {
            return $tracking;
        }

        $tracking['ai_search'] = ['used' => true, 'match' => $aiSearch['match']];

        $shown = [];
        foreach ($items as $item) {
            $shown[(string)$item['entity_id']] = true;
        }

        foreach ($apiResponse['documents'] ?? [] as $doc) {
            $productId = (string)($doc['id'] ?? '');
            $aiMatch = $doc['ai_match'] ?? null;
            if (isset($shown[$productId]) && in_array($aiMatch, self::PRODUCT_AI_MATCH_VALUES, true)) {
                $tracking['ai_matches'][] = ['product_id' => (int)$productId, 'ai_match' => $aiMatch];
            }
        }

        return $tracking;
    }

    /**
     * Extract product IDs from API documents
     *
     * @param array $documents
     * @return array
     */
    private function extractProductIds(array $documents): array
    {
        $ids = [];
        foreach ($documents as $doc) {
            if (!empty($doc['id'])) {
                $ids[] = $doc['id'];
            }
        }
        return $ids;
    }

    /**
     * Load Magento products by IDs
     *
     * @param array $productIds
     * @return array Indexed by product ID
     */
    private function loadProductsByIds(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        $this->logger->debug('Loading products from Magento', ['ids' => $productIds]);

        try {
            // The index follows the shop with a delay; a product disabled, hidden from search or taken off
            // this website since then is not shown.
            $searchCriteria = $this->searchCriteriaBuilder
                ->addFilter('entity_id', $productIds, 'in')
                ->addFilter('status', Status::STATUS_ENABLED)
                ->addFilter('visibility', [Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH], 'in')
                ->create();

            $searchResults = $this->productRepository->getList($searchCriteria);

            $products = [];
            foreach ($searchResults->getItems() as $product) {
                $products[$product->getId()] = $product;
            }

            $this->logger->debug('Loaded products', ['count' => count($products)]);

            return $this->onThisWebsite($products);
        } catch (\Exception $e) {
            $this->logger->error('Failed to load products', ['error' => $e->getMessage()]);
            // An empty page would read as "nothing found"; the caller falls back to the shop's own search.
            throw $e;
        }
    }

    /**
     * Drop the products taken off this website. Looked up after the load because the repository's
     * website_id filter does not exist for GraphQL requests.
     *
     * @param array $products Indexed by product ID
     * @return array
     */
    private function onThisWebsite(array $products): array
    {
        if (empty($products)) {
            return [];
        }

        try {
            $websiteId = (int)$this->storeManager->getStore()->getWebsiteId();
            $websites = $this->productWebsite->getWebsites(array_keys($products));
        } catch (\Throwable $e) {
            $this->logger->error('Could not check the products\' website', ['error' => $e->getMessage()]);

            return $products;
        }

        return array_filter($products, static function ($productId) use ($websites, $websiteId): bool {
            return in_array($websiteId, $websites[$productId] ?? []);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Map API documents to GraphQL items using loaded Magento products
     *
     * @param array $documents
     * @param array $magentoProducts
     * @return array
     */
    private function mapToGraphQlItems(array $documents, array $magentoProducts): array
    {
        $items = [];

        foreach ($documents as $doc) {
            $productId = $doc['id'] ?? null;

            if ($productId && isset($magentoProducts[$productId])) {
                $product = $magentoProducts[$productId];

                $items[] = [
                    'entity_id' => $product->getId(),
                    'type_id' => $product->getTypeId(),
                    'sku' => $product->getSku(),
                    'name' => $product->getName(),
                    'url_key' => $product->getUrlKey(),
                    'model' => $product,
                    'uid' => base64_encode((string)$product->getId()),
                    '__typename' => $this->getTypeName($product->getTypeId()),
                    'sort_popularity' => $this->popularityExtractor->getSortPopularity($product->getData('mm_popularity')),
                    'sort_popularity_sales' => $this->popularityExtractor->getSortPopularitySales($product->getData('mm_popularity')),
                ];
            } else {
                $this->logger->warning('Product not found in Magento', ['id' => $productId]);
            }
        }

        return $items;
    }

    /**
     * Get GraphQL typename for product type
     *
     * @param string $typeId
     * @return string
     */
    private function getTypeName(string $typeId): string
    {
        $typeMap = [
            'simple' => 'SimpleProduct',
            'configurable' => 'ConfigurableProduct',
            'bundle' => 'BundleProduct',
            'grouped' => 'GroupedProduct',
            'virtual' => 'VirtualProduct',
            'downloadable' => 'DownloadableProduct',
        ];

        return $typeMap[$typeId] ?? 'SimpleProduct';
    }

    /**
     * Create empty result set
     *
     * @param int $pageSize
     * @param int $currentPage
     * @return array
     */
    public function getEmptyResults(int $pageSize, int $currentPage): array
    {
        return $this->map(['documents' => [], 'total' => 0], $pageSize, $currentPage);
    }
}
