<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Resolver;

use BradSearch\SearchGraphQl\Api\PriceCalculatorInterface;
use BradSearch\SearchGraphQl\Api\PricePreloaderInterface;
use BradSearch\SearchGraphQl\Model\Api\Auth\ApiKeyValidator;
use BradSearch\SearchGraphQl\Model\Price\CalculatedPriceMapper;
use BradSearch\SearchGraphQl\Model\Sync\FetchRecorder;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\DB\Select;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolver for bradProducts query — direct MySQL product listing for BradSearch sync.
 *
 * Bypasses ElasticSearch entirely. Applies no stock filter of its own.
 * Requires valid X-BradSearch-Api-Key header.
 */
class BradProducts implements ResolverInterface
{
    /**
     * Attributes needed by Load 1 (BradProducts collection).
     * Load 2 (ProductDataLoader) handles searchable/filterable attributes separately.
     */
    private const COLLECTION_ATTRIBUTES = [
        'name',
        'sku',
        'url_key',
        'image',
        'short_description',
        'description',
        'price',
        'price_type',
        'special_price',
        'special_from_date',
        'special_to_date',
        'tax_class_id',
        'mm_popularity',
    ];

    /**
     * @var ApiKeyValidator
     */
    private ApiKeyValidator $apiKeyValidator;

    /**
     * @var CollectionFactory
     */
    private CollectionFactory $collectionFactory;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var PriceCalculatorInterface
     */
    private PriceCalculatorInterface $priceCalculator;

    /**
     * @var CalculatedPriceMapper
     */
    private CalculatedPriceMapper $priceMapper;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var FetchRecorder
     */
    private FetchRecorder $fetchRecorder;

    /**
     * @param ApiKeyValidator $apiKeyValidator
     * @param CollectionFactory $collectionFactory
     * @param StoreManagerInterface $storeManager
     * @param PriceCalculatorInterface $priceCalculator
     * @param CalculatedPriceMapper $priceMapper
     * @param LoggerInterface $logger
     * @param FetchRecorder $fetchRecorder
     */
    public function __construct(
        ApiKeyValidator $apiKeyValidator,
        CollectionFactory $collectionFactory,
        StoreManagerInterface $storeManager,
        PriceCalculatorInterface $priceCalculator,
        CalculatedPriceMapper $priceMapper,
        LoggerInterface $logger,
        FetchRecorder $fetchRecorder
    ) {
        $this->apiKeyValidator = $apiKeyValidator;
        $this->collectionFactory = $collectionFactory;
        $this->storeManager = $storeManager;
        $this->priceCalculator = $priceCalculator;
        $this->priceMapper = $priceMapper;
        $this->logger = $logger;
        $this->fetchRecorder = $fetchRecorder;
    }

    /**
     * @inheritdoc
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $storeId = (int)$this->storeManager->getStore()->getId();

        if (!$this->apiKeyValidator->isValidRequest($storeId)) {
            throw new GraphQlAuthorizationException(__('Invalid or missing BradSearch API key.'));
        }

        $pageSize = (int)($args['pageSize'] ?? 20);
        $currentPage = (int)($args['currentPage'] ?? 0);
        $filters = $args['filter'] ?? [];

        if ($pageSize < 1 || $pageSize > 300) {
            throw new GraphQlInputException(__('pageSize must be between 1 and 300.'));
        }
        if ($currentPage < 0) {
            throw new GraphQlInputException(__('currentPage must be >= 0.'));
        }

        // Read before any product data, so a change made while BradSearch reads is after this cursor.
        $syncCursor = $this->fetchRecorder->cursor($storeId);

        $collection = $this->collectionFactory->create();

        $collection->addAttributeToSelect(self::COLLECTION_ATTRIBUTES);
        $collection->setStoreId($storeId);
        $collection->addStoreFilter($storeId);

        // Filter out disabled products
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);

        // Filter out "Not Visible Individually" products
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);

        // Apply filters
        $namedIds = null;
        if (!empty($filters['entity_id']['eq'])) {
            $collection->addFieldToFilter('entity_id', ['eq' => (int)$filters['entity_id']['eq']]);
            $namedIds = [(int)$filters['entity_id']['eq']];
        }
        if (!empty($filters['entity_id']['in'])) {
            $entityIds = array_map('intval', $filters['entity_id']['in']);
            $collection->addFieldToFilter('entity_id', ['in' => $entityIds]);
            $namedIds = array_merge($namedIds ?? [], $entityIds);
        }

        // The sync fetches pages over hours and treats a product it never saw as removed from the
        // shop. Without an ORDER BY, MySQL returns offset pages in plan order, so a product can move
        // between pages mid-run and never be seen. entity_id is immutable, so its order is stable.
        $collection->addAttributeToSort('entity_id', Collection::SORT_ORDER_ASC);

        // A recorded page range starts at the previous page's last product. Finding it with a second
        // query walks the same rows as the page itself, so the page reads one row earlier instead.
        // Magento sets its own limit only when a page size is set.
        $readsPreviousLast = $syncCursor !== null && $namedIds === null && $currentPage > 0;
        if ($readsPreviousLast) {
            $collection->getSelect()->limit($pageSize + 1, $currentPage * $pageSize - 1);
        } else {
            $collection->setPageSize($pageSize);
            $collection->setCurPage($currentPage + 1);
        }

        $items = [];
        $skippedIds = [];
        $fetchedIds = [];
        $products = [];
        foreach ($collection as $product) {
            $products[] = $product;
        }

        if ($syncCursor !== null) {
            $this->fetchRecorder->compare($storeId, $namedIds ?? array_map(static function ($product): int {
                return (int)$product->getId();
            }, $products));
        }

        $previousLastId = null;
        $rangeHasEnd = true;
        if ($readsPreviousLast) {
            if (count($products) === $pageSize + 1) {
                $previousLastId = (int)array_shift($products)->getId();
            } else {
                // Fewer rows than asked for: the last page, or a module took rows out after load. The first
                // row left may then be a product of this page, so the previous page's last one is looked up.
                $previousLastId = $this->previousPageLastId($collection, $currentPage * $pageSize);
                $firstId = $products === [] ? $previousLastId : (int)$products[0]->getId();
                if ($products !== [] && $firstId === $previousLastId) {
                    array_shift($products);
                } elseif ($firstId !== $previousLastId) {
                    // The two reads disagree on where the page starts, so the range takes the earlier
                    // start and no end: too wide a range only sends a changed product once more.
                    $previousLastId = min($previousLastId, $firstId);
                    $rangeHasEnd = false;
                }
            }
        }

        $this->preloadPrices($products, $storeId);

        foreach ($products as $product) {
            $entityId = $product->getId();
            $fetchedIds[] = (int)$entityId;

            try {
                $items[] = $this->buildItem($product, $storeId);
            } catch (Throwable $e) {
                // One product that cannot be priced must not void the other 299 on the page. The
                // sync reads skipped_count, so the product is accounted for rather than read as a
                // hole in the enumeration.
                $skippedIds[] = (int)$entityId;
                $this->fetchRecorder->recordFailure($storeId, (int)$entityId);
                $this->logger->error('bradProducts: product left out of the page because it could not be built', [
                    'entity_id' => $entityId,
                    'store_id' => $storeId,
                    'error' => $e->getMessage(),
                    'exception' => get_class($e),
                ]);
            }
        }

        if ($syncCursor !== null) {
            if ($namedIds !== null) {
                $this->fetchRecorder->record($storeId, $syncCursor, array_merge($namedIds, $fetchedIds));
            } else {
                $lastId = $rangeHasEnd && count($fetchedIds) === $pageSize ? max($fetchedIds) : null;
                $compareToId = null;
                if ($lastId === null && $this->fetchRecorder->isCompared($storeId)) {
                    // Nothing there: the last page, which stands for every product after it.
                    $compareToId = $this->idBefore($collection, ($currentPage + 1) * $pageSize)
                        ?? $this->fetchRecorder->lastIdToCompare($fetchedIds === [] ? $previousLastId ?? 0 : max($fetchedIds));
                }
                $this->fetchRecorder->recordRange(
                    $storeId,
                    $syncCursor,
                    $previousLastId ?? 0,
                    $lastId,
                    $pageSize > 1,
                    $compareToId
                );
            }
        } elseif ($namedIds === null) {
            // No real-time sync to protect here, but the catalog check waits for this full sync all the same.
            $this->fetchRecorder->recordRange($storeId, null, 0, null, $pageSize > 1);
        }

        // Read after the page has loaded. Plugins that filter the collection on load (stock, third
        // party) have applied by then, so the count matches what the pages deliver. Counted before
        // load it overstated the catalog, and the sync fetched empty pages past the real end.
        $totalCount = $collection->getSize();

        $totalPages = $pageSize > 0 ? (int)ceil($totalCount / $pageSize) : 0;

        return [
            'total_count' => $totalCount,
            'items' => $items,
            'skipped_count' => count($skippedIds),
            'skipped_ids' => $skippedIds,
            'page_info' => [
                'page_size' => $pageSize,
                'current_page' => $currentPage,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @param Product $product
     * @param int $storeId
     * @return array
     */
    /**
     * The id this collection now has just before $offset, so a page's range starts where the previous page
     * ended even when products between the two were missing when this page was read. Only for a page that
     * loaded fewer rows than it asked for; a full page read that row itself.
     *
     * @param Collection $collection
     * @param int $offset
     * @return int 0 when the collection is empty
     */
    private function previousPageLastId(Collection $collection, int $offset): int
    {
        $id = $this->idBefore($collection, $offset);
        if ($id !== null) {
            return $id;
        }

        // Past the end: this page stands for every id after the collection's last product.
        $select = $this->idSelect($collection)->reset(Select::ORDER)->order('e.entity_id DESC')->limit(1);

        return (int)$collection->getConnection()->fetchOne($select);
    }

    /**
     * @param Collection $collection
     * @param int $offset
     * @return int|null The id the collection now has just before $offset, null when it ends earlier
     */
    private function idBefore(Collection $collection, int $offset): ?int
    {
        $id = $collection->getConnection()->fetchOne($this->idSelect($collection)->limit(1, $offset - 1));

        return $id === false || $id === null ? null : (int)$id;
    }

    /**
     * @param Collection $collection
     * @return Select
     */
    private function idSelect(Collection $collection): Select
    {
        $select = clone $collection->getSelect();

        return $select->reset(Select::COLUMNS)
            ->reset(Select::LIMIT_COUNT)
            ->reset(Select::LIMIT_OFFSET)
            ->columns('e.entity_id');
    }

    /**
     * Preloading only saves queries, so a failure is logged and the products are priced without it.
     *
     * @param Product[] $products
     * @param int $storeId
     * @return void
     */
    private function preloadPrices(array $products, int $storeId): void
    {
        if ($products === [] || !$this->priceCalculator instanceof PricePreloaderInterface) {
            return;
        }

        try {
            $this->priceCalculator->preload($products, $storeId);
        } catch (Throwable $e) {
            $this->logger->warning('bradProducts: prices could not be preloaded for the page', [
                'store_id' => $storeId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
        }
    }

    private function buildItem(Product $product, int $storeId): array
    {
        $productData = $product->getData();
        $productData['model'] = $product;

        $calculated = $this->priceCalculator->calculate($product, $storeId);
        $productData['calculated_price'] = $calculated !== null
            ? $this->priceMapper->toGraphQlArray($calculated)
            : null;

        return $productData;
    }
}
