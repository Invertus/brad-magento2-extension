<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Resolver;

use ArrayIterator;
use ArrayObject;
use BradSearch\SearchGraphQl\Api\Data\CalculatedPriceInterface;
use BradSearch\SearchGraphQl\Api\PriceCalculatorInterface;
use BradSearch\SearchGraphQl\Api\PricePreloaderInterface;
use BradSearch\SearchGraphQl\Model\Api\Auth\ApiKeyValidator;
use BradSearch\SearchGraphQl\Model\Price\CalculatedPriceMapper;
use BradSearch\SearchGraphQl\Model\Resolver\BradProducts;
use BradSearch\SearchGraphQl\Model\Sync\FetchRecorder;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The enumeration contract the sync relies on: stable page order, an honest total, and
 * products the page could not build reported rather than silently dropped.
 */
class BradProductsResolveTest extends TestCase
{
    private BradProducts $resolver;
    private Collection&MockObject $collection;
    private CollectionFactory&Stub $collectionFactory;
    private PriceCalculatorInterface&Stub $priceCalculator;
    private LoggerInterface&MockObject $logger;
    private FetchRecorder&MockObject $fetchRecorder;

    protected function setUp(): void
    {
        $this->collection = $this->createMock(Collection::class);
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($this->collection);

        $this->collectionFactory = $collectionFactory;
        $this->priceCalculator = $this->createStub(PriceCalculatorInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->fetchRecorder = $this->createMock(FetchRecorder::class);

        $this->resolver = $this->resolverWith($this->priceCalculator);
    }

    public function testTheSyncCursorIsReadBeforeThePageLoads(): void
    {
        $calls = [];
        $this->fetchRecorder->method('cursor')->willReturnCallback(function () use (&$calls): ?array {
            $calls[] = 'cursor';
            return [400, 70];
        });
        $this->collection->method('getIterator')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'load';
            return new ArrayIterator([]);
        });

        $this->resolve();

        $this->assertSame(['cursor', 'load'], $calls);
    }

    public function testNamedProductsAreRecordedWhetherOrNotTheyCameBack(): void
    {
        // BradSearch reads a named product it does not get back as removed.
        $this->fetchRecorder->method('cursor')->with(1)->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(11)]);
        $this->fetchRecorder->expects($this->never())->method('recordRange');
        $this->fetchRecorder->expects($this->once())->method('record')
            ->with(1, [400, 70], $this->callback(function (array $ids): bool {
                return array_values(array_unique($ids)) === [11, 12, 13];
            }));

        $this->resolve(['pageSize' => 300, 'currentPage' => 0, 'filter' => ['entity_id' => ['in' => ['11', '12', '13']]]]);
    }

    public function testAFullFirstPageStandsForTheIdsUpToItsLastProduct(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(5), $this->product(9)]);
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 0, 9, true);

        $this->resolve(['pageSize' => 2, 'currentPage' => 0]);
    }

    /**
     * Before they are built: FetchRecorder compares them again when the request ends.
     */
    public function testNamedProductsAreComparedAlsoWhenTheyAreNotReturned(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $compared = false;
        $this->fetchRecorder->expects($this->once())->method('compare')->with(1, [5, 6])->willReturnCallback(
            static function () use (&$compared): void {
                $compared = true;
            }
        );
        $this->priceCalculator->method('calculate')->willReturnCallback(function () use (&$compared) {
            $this->assertTrue($compared);
            return null;
        });
        $this->collectionYields([$this->product(5)]);

        $this->resolve(['filter' => ['entity_id' => ['in' => ['5', '6']]], 'pageSize' => 300, 'currentPage' => 0]);
    }

    /**
     * brad-app asks for one product to learn how many there are. That is not a full sync.
     */
    public function testAPageOfOneProductIsNotAFullSync(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(5)]);
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 0, 5, false);

        $this->resolve(['pageSize' => 1, 'currentPage' => 0]);
    }

    public function testALaterPageReadsThePreviousPagesLastProductInTheSameQuery(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $previous = $this->product(4);
        $priced = [];
        $this->priceCalculator->method('calculate')->willReturnCallback(
            function (Product $product) use (&$priced) {
                $priced[] = $product->getId();
                return null;
            }
        );
        $this->collectionYields([$previous, $this->product(5), $this->product(6)]);
        $limits = $this->recordSelectLimits();
        $this->collection->expects($this->never())->method('setPageSize');
        $this->collection->expects($this->never())->method('setCurPage');
        $this->collection->expects($this->never())->method('getConnection');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, 6);
        $this->fetchRecorder->expects($this->never())->method('recordFailure');

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame([[3, 1]], $limits->getArrayCopy(), 'one row before the page, then the page');
        $this->assertSame([5, 6], array_column($result['items'], 'entity_id'));
        $this->assertSame([5, 6], $priced, 'the previous page\'s product is not priced');
        $this->assertSame(0, $result['skipped_count']);
    }

    public function testAShortLaterPageLooksUpThePreviousPagesLastProduct(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(4), $this->product(5)]);
        $limits = $this->previousLastLookupReturns('4');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null);

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame([[3, 1], [1, 1]], $limits->getArrayCopy(), 'the page, then the one row before it');
        $this->assertSame([5], array_column($result['items'], 'entity_id'));
    }

    /**
     * The page's own last id is looked up, so the products a module or a status left out of it are compared and the
     * rest of the catalog is not.
     */
    public function testAShortPageIsComparedUpToItsOwnLastRow(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->fetchRecorder->method('isCompared')->with(1)->willReturn(true);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(4), $this->product(5)]);
        $limits = $this->previousLastLookupReturns('4', '9');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null, true, 9);

        $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame([[3, 1], [1, 1], [1, 3]], $limits->getArrayCopy());
    }

    public function testTheLastPageIsComparedToTheEndOfTheCatalog(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->fetchRecorder->method('isCompared')->willReturn(true);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(4), $this->product(5)]);
        $this->previousLastLookupReturns('4', false);
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null, true, null);

        $this->resolve(['pageSize' => 2, 'currentPage' => 1]);
    }

    public function testTheLastPageIsNotComparedFurtherThanTheRecorderSays(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->fetchRecorder->method('isCompared')->willReturn(true);
        $this->fetchRecorder->expects($this->once())->method('lastIdToCompare')->with(5)->willReturn(1005);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(4), $this->product(5)]);
        $this->previousLastLookupReturns('4', false);
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null, true, 1005);

        $this->resolve(['pageSize' => 2, 'currentPage' => 1]);
    }

    public function testAProductIsKeptWhenThePreviousPagesLastOneWasTakenOutAfterLoad(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        // The query read 4, 5 and 6; a module then took 4 out, so 5 is the first row left.
        $this->collectionYields([$this->product(5), $this->product(6)]);
        $this->previousLastLookupReturns('4');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null);

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame([5, 6], array_column($result['items'], 'entity_id'));
    }

    public function testOnlyTheFirstRowIsEverLeftOut(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(4), $this->product(5), $this->product(6)]);
        // The catalog changed between the page's query and the lookup, which now answers a product of the page.
        $this->previousLastLookupReturns('5');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null);

        $result = $this->resolve(['pageSize' => 3, 'currentPage' => 1]);

        $this->assertSame([4, 5, 6], array_column($result['items'], 'entity_id'));
    }

    public function testAnEmptyPageRightAfterTheLastProductStartsAtThatProduct(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->collectionYields([$this->product(4)]);
        $this->previousLastLookupReturns('4');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 4, null);

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame([], $result['items']);
    }

    public function testAPagePastTheEndStartsAtTheCollectionsLastProduct(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->collectionYields([]);
        $this->previousLastLookupReturns(false, '77');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, [400, 70], 77, null);

        $this->resolve(['pageSize' => 2, 'currentPage' => 9]);
    }

    public function testALaterPageWithoutLiveSyncIsPagedByTheCollection(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn(null);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(5), $this->product(6)]);
        $this->collection->expects($this->once())->method('setPageSize')->with(2);
        $this->collection->expects($this->once())->method('setCurPage')->with(2);
        $this->collection->expects($this->never())->method('getSelect');

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame([5, 6], array_column($result['items'], 'entity_id'));
    }

    public function testNamedProductsOnALaterPageArePagedByTheCollection(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->collectionYields([$this->product(13)]);
        $this->collection->expects($this->once())->method('setPageSize')->with(2);
        $this->collection->expects($this->once())->method('setCurPage')->with(2);
        $this->collection->expects($this->never())->method('getSelect');
        $this->fetchRecorder->expects($this->once())->method('record');

        $result = $this->resolve(
            ['pageSize' => 2, 'currentPage' => 1, 'filter' => ['entity_id' => ['in' => ['11', '12', '13']]]]
        );

        $this->assertSame([13], array_column($result['items'], 'entity_id'));
    }

    public function testTheFirstPageIsPagedByTheCollection(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->collectionYields([]);
        $this->collection->expects($this->once())->method('setPageSize')->with(2);
        $this->collection->expects($this->once())->method('setCurPage')->with(1);
        $this->collection->expects($this->never())->method('getSelect');

        $this->resolve(['pageSize' => 2, 'currentPage' => 0]);
    }

    /**
     * The catalog check pauses for a full sync of any store view, also one with real-time sync off.
     */
    public function testAFullSyncPageIsNotedWithoutALiveSyncCursor(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn(null);
        $this->collectionYields([]);
        $this->fetchRecorder->expects($this->never())->method('record');
        $this->fetchRecorder->expects($this->once())->method('recordRange')->with(1, null, 0, null, true);

        $this->resolve();
    }

    public function testNamedProductsAreNotRecordedWithoutALiveSyncCursor(): void
    {
        $this->fetchRecorder->method('cursor')->willReturn(null);
        $this->collectionYields([]);
        $this->fetchRecorder->expects($this->never())->method('record');
        $this->fetchRecorder->expects($this->never())->method('recordRange');

        $this->resolve(['pageSize' => 300, 'currentPage' => 0, 'filter' => ['entity_id' => ['in' => ['5']]]]);
    }

    public function testOrdersThePageByEntityIdAscending(): void
    {
        $this->collection
            ->expects($this->once())
            ->method('addAttributeToSort')
            ->with('entity_id', Collection::SORT_ORDER_ASC);
        $this->collectionYields([]);

        $this->resolve();
    }

    public function testReadsTheTotalAfterThePageHasLoaded(): void
    {
        // A count taken before load misses whatever collection plugins add on load, overstating the
        // catalog and sending the sync to fetch empty pages past the real end.
        $calls = [];
        $this->collection->method('getIterator')->willReturnCallback(
            function () use (&$calls) {
                $calls[] = 'load';
                return new ArrayIterator([]);
            }
        );
        $this->collection->method('getSize')->willReturnCallback(
            function () use (&$calls) {
                $calls[] = 'count';
                return 7;
            }
        );

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 0]);

        $this->assertSame(['load', 'count'], $calls);
        $this->assertSame(7, $result['total_count']);
        $this->assertSame(4, $result['page_info']['total_pages']);
    }

    public function testThePageIsPreloadedOnceBeforeItsFirstProductIsPriced(): void
    {
        $calls = [];
        $calculator = new class ($calls) implements PriceCalculatorInterface, PricePreloaderInterface {
            private array $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function preload(array $products, int $storeId): void
            {
                $this->calls[] = ['preload', array_map(fn ($product) => $product->getId(), $products), $storeId];
            }

            public function calculate(ProductInterface $product, int $storeId): ?CalculatedPriceInterface
            {
                $this->calls[] = ['calculate', $product->getId()];
                return null;
            }
        };
        $this->resolver = $this->resolverWith($calculator);
        $this->fetchRecorder->method('cursor')->willReturn([400, 70]);
        $this->collectionYields([$this->product(4), $this->product(5), $this->product(6)]);
        $this->recordSelectLimits();

        $this->resolve(['pageSize' => 2, 'currentPage' => 1]);

        $this->assertSame(
            [['preload', [5, 6], 1], ['calculate', 5], ['calculate', 6]],
            $calls,
            'the previous page\'s product is not preloaded'
        );
    }

    public function testAPageIsStillPricedWhenPreloadingFails(): void
    {
        $calculator = new class implements PriceCalculatorInterface, PricePreloaderInterface {
            public function preload(array $products, int $storeId): void
            {
                throw new RuntimeException('no such table');
            }

            public function calculate(ProductInterface $product, int $storeId): ?CalculatedPriceInterface
            {
                return null;
            }
        };
        $this->resolver = $this->resolverWith($calculator);
        $this->collectionYields([$this->product(5), $this->product(6)]);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->anything(), $this->callback(fn (array $context) => $context['error'] === 'no such table'));
        $this->fetchRecorder->expects($this->never())->method('recordFailure');

        $result = $this->resolve(['pageSize' => 2, 'currentPage' => 0]);

        $this->assertSame([5, 6], array_column($result['items'], 'entity_id'));
        $this->assertSame(0, $result['skipped_count']);
    }

    public function testAnEmptyPageIsNotPreloaded(): void
    {
        $calculator = new class implements PriceCalculatorInterface, PricePreloaderInterface {
            public int $preloads = 0;

            public function preload(array $products, int $storeId): void
            {
                $this->preloads++;
            }

            public function calculate(ProductInterface $product, int $storeId): ?CalculatedPriceInterface
            {
                return null;
            }
        };
        $this->resolver = $this->resolverWith($calculator);
        $this->collectionYields([]);

        $this->resolve(['pageSize' => 2, 'currentPage' => 0]);

        $this->assertSame(0, $calculator->preloads);
    }

    public function testAProductThatCannotBePricedIsLeftOutAndCounted(): void
    {
        $good = $this->product(11);
        $bad = $this->product(12);
        $this->priceCalculator->method('calculate')->willReturnCallback(
            function (Product $product) use ($bad) {
                if ($product === $bad) {
                    throw new RuntimeException('no price for you');
                }
                return $this->createMock(CalculatedPriceInterface::class);
            }
        );
        $this->logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->anything(),
                $this->callback(fn (array $context) => $context['entity_id'] === 12 && $context['error'] === 'no price for you')
            );
        $this->collectionYields([$good, $bad]);
        $this->fetchRecorder->expects($this->once())->method('recordFailure')->with(1, 12);

        $result = $this->resolve();

        $this->assertCount(1, $result['items']);
        $this->assertSame(11, $result['items'][0]['entity_id']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertSame([12], $result['skipped_ids']);
        $this->assertSame(2, $result['total_count'], 'the skipped product is still part of the total');
    }

    public function testACleanPageReportsNothingSkipped(): void
    {
        $this->priceCalculator->method('calculate')->willReturn(null);
        $this->logger->expects($this->never())->method('error');
        $this->collectionYields([$this->product(1), $this->product(2)]);

        $result = $this->resolve();

        $this->assertCount(2, $result['items']);
        $this->assertSame(0, $result['skipped_count']);
        $this->assertSame([], $result['skipped_ids']);
        $this->assertNull($result['items'][0]['calculated_price']);
    }

    /**
     * @param array<string, mixed>|null $args
     * @return array<string, mixed>
     */
    private function resolve(?array $args = null): array
    {
        return $this->resolver->resolve(
            $this->createStub(Field::class),
            null,
            $this->createStub(ResolveInfo::class),
            null,
            $args ?? ['pageSize' => 300, 'currentPage' => 0]
        );
    }

    /**
     * @param Product[] $products
     */
    private function collectionYields(array $products): void
    {
        $this->collection->method('getIterator')->willReturn(new ArrayIterator($products));
        $this->collection->method('getSize')->willReturn(count($products));
    }

    /**
     * What the lookup of the previous page's last product reads, one value per query. Fails the test when
     * the lookup runs more or fewer queries than that.
     *
     * @param string|false ...$ids
     * @return ArrayObject Every limit set on the select, as [count, offset]
     */
    private function previousLastLookupReturns(...$ids): ArrayObject
    {
        $limits = $this->recordSelectLimits();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->exactly(count($ids)))->method('fetchOne')
            ->willReturnOnConsecutiveCalls(...$ids);
        $this->collection->method('getConnection')->willReturn($connection);

        return $limits;
    }

    /**
     * The collection's select, recording every limit set on it as [count, offset]
     */
    private function recordSelectLimits(): ArrayObject
    {
        $limits = new ArrayObject();
        $select = $this->createMock(Select::class);
        $select->method('limit')->willReturnCallback(function ($count, $offset) use ($select, $limits) {
            $limits[] = [$count, $offset];
            return $select;
        });
        foreach (['reset', 'columns', 'order'] as $chained) {
            $select->method($chained)->willReturnSelf();
        }
        $this->collection->method('getSelect')->willReturn($select);

        return $limits;
    }

    private function resolverWith(PriceCalculatorInterface $priceCalculator): BradProducts
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $apiKeyValidator = $this->createStub(ApiKeyValidator::class);
        $apiKeyValidator->method('isValidRequest')->willReturn(true);
        $priceMapper = $this->createStub(CalculatedPriceMapper::class);
        $priceMapper->method('toGraphQlArray')->willReturn(['final_price' => ['value' => 1.0]]);

        return new BradProducts(
            $apiKeyValidator,
            $this->collectionFactory,
            $storeManager,
            $priceCalculator,
            $priceMapper,
            $this->logger,
            $this->fetchRecorder
        );
    }

    private function product(int $entityId): Product&Stub
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($entityId);
        $product->method('getData')->willReturn(['entity_id' => $entityId, 'sku' => "sku-{$entityId}"]);

        return $product;
    }
}
