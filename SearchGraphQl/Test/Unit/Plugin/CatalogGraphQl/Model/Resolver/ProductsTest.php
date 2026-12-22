<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Plugin\CatalogGraphQl\Model\Resolver;

use BradSearch\SearchGraphQl\Model\MockData\AggregationsProvider;
use BradSearch\SearchGraphQl\Model\MockData\ProductsProvider;
use BradSearch\SearchGraphQl\Model\SearchTermFilter;
use BradSearch\SearchGraphQl\Model\SidebarFilters;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use BradSearch\SearchGraphQl\Plugin\CatalogGraphQl\Model\Resolver\Products;
use GraphQL\Language\AST\NameNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductsTest extends TestCase
{
    private Products $subject;
    private ScopeConfigInterface&MockObject $scopeConfigMock;
    private StoreManagerInterface&MockObject $storeManagerMock;
    private ProductsProvider&MockObject $productsProviderMock;
    /** @var AggregationsProvider&\PHPUnit\Framework\MockObject\MockObject */
    private $aggregationsProviderMock;
    private LoggerInterface&MockObject $loggerMock;
    private Field&MockObject $fieldMock;
    private ResolveInfo&MockObject $resolveInfoMock;

    /**
     * Test that plugin does not intercept when BradSearch is disabled
     */
    public function testAroundResolveWhenBradSearchDisabled(): void
    {
        $args = ['search' => 'test query'];
        $expectedResult = ['items' => [], 'total_count' => 0];

        // Mock BradSearch disabled
        $this->scopeConfigMock
            ->expects($this->once())
            ->method('getValue')
            ->willReturn(false);

        // Mock operation name
        $this->setOperationName('ProductSearch');

        // Expect proceed to be called
        $proceed = function () use ($expectedResult) {
            return $expectedResult;
        };

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            $proceed,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($expectedResult, $result);
    }

    /**
     * Test that plugin does not intercept when search parameter is missing
     */
    public function testAroundResolveWhenNoSearchParameter(): void
    {
        $args = ['filter' => ['category_id' => ['eq' => '5']]];
        $expectedResult = ['items' => [], 'total_count' => 0];

        // Expect proceed to be called without checking BradSearch config
        $proceed = function () use ($expectedResult) {
            return $expectedResult;
        };

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            $proceed,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($expectedResult, $result);
    }

    /**
     * Test that plugin does not intercept when operation is not ProductSearch
     */
    public function testAroundResolveWhenNotProductSearchOperation(): void
    {
        $args = ['search' => 'test query'];
        $expectedResult = ['items' => [], 'total_count' => 0];

        // Mock different operation name
        $this->setOperationName('CategoryProducts');

        // Expect proceed to be called
        $proceed = function () use ($expectedResult) {
            return $expectedResult;
        };

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            $proceed,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($expectedResult, $result);
    }

    /**
     * Test that plugin intercepts when BradSearch is enabled with ProductSearch operation
     */
    public function testAroundResolveWhenBradSearchEnabledWithSearch(): void
    {
        $searchTerm = 'test query';
        $pageSize = 24;
        $currentPage = 2;
        $filters = ['color' => ['eq' => 'red']];
        $sort = ['price' => 'ASC'];

        $args = [
            'search' => $searchTerm,
            'pageSize' => $pageSize,
            'currentPage' => $currentPage,
            'filter' => $filters,
            'sort' => $sort,
        ];

        $bradSearchResult = [
            'items' => [['sku' => 'TEST-SKU']],
            'total_count' => 100,
        ];

        // Mock BradSearch enabled
        $this->scopeConfigMock
            ->expects($this->once())
            ->method('getValue')
            ->willReturn(true);

        // Mock operation name
        $this->setOperationName('ProductSearch');

        // Expect ProductsProvider to be called
        $this->productsProviderMock
            ->expects($this->once())
            ->method('getSearchResults')
            ->with($searchTerm, $pageSize, $currentPage, $filters, $sort)
            ->willReturn($bradSearchResult);

        // Proceed should NOT be called
        $proceed = function () {
            $this->fail('Proceed should not be called when BradSearch intercepts');
        };

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            $proceed,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($bradSearchResult + ['search_term' => $searchTerm, 'filters' => $filters], $result);
    }

    /**
     * Test operation name extraction from $_GET fallback
     */
    public function testAroundResolveWithGetParameterOperationName(): void
    {
        $_GET['operationName'] = 'ProductSearch';

        $args = ['search' => 'test'];
        $bradSearchResult = ['items' => [], 'total_count' => 0];

        // Mock BradSearch enabled
        $this->scopeConfigMock
            ->expects($this->once())
            ->method('getValue')
            ->willReturn(true);

        // Expect ProductsProvider to be called
        $this->productsProviderMock
            ->expects($this->once())
            ->method('getSearchResults')
            ->willReturn($bradSearchResult);

        $proceed = function () {
            $this->fail('Should not proceed');
        };

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            $proceed,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($bradSearchResult + ['search_term' => 'test', 'filters' => []], $result);

        unset($_GET['operationName']);
    }

    /**
     * Test with default pagination parameters
     */
    public function testAroundResolveWithDefaultPagination(): void
    {
        $args = ['search' => 'test'];

        // Mock BradSearch enabled
        $this->scopeConfigMock
            ->expects($this->once())
            ->method('getValue')
            ->willReturn(true);

        // Mock operation name
        $this->setOperationName('ProductSearch');

        // Expect default pagination values
        $this->productsProviderMock
            ->expects($this->once())
            ->method('getSearchResults')
            ->with('test', 18, 1, [], [])
            ->willReturn(['items' => [], 'total_count' => 0]);

        $proceed = function () {
            return [];
        };

        $this->subject->aroundResolve(
            new \stdClass(),
            $proceed,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );
    }

    public function testJunkTermFallsBackWithoutCallingApiOrLogging(): void
    {
        $args = ['search' => 'tsepnye-pily/akkumulyatornye-pily.html'];
        $fallback = ['items' => [], 'total_count' => 0];

        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('ProductSearch');

        $this->productsProviderMock->expects($this->never())->method('getSearchResults');
        $this->loggerMock->expects($this->never())->method('error');

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            fn () => $fallback,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($fallback, $result);
    }

    public function testFilterSearchCarriesTheFacetsSoNoStubIsLeftWithoutThem(): void
    {
        $facets = ['brand' => ['attribute_code' => 'brand']];
        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('getProductFiltersBySearch');
        $this->aggregationsProviderMock->method('getAggregations')->with('drill', [])->willReturn($facets);

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            fn () => $this->fail('Proceed should not be called'),
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            ['search' => 'drill']
        );

        $this->assertSame($facets, $result['bradsearch_aggregations']);
    }

    public function testFilterSearchFallsBackToTheShopsOwnSearchWhenTheApiFails(): void
    {
        $native = ['total_count' => 7, 'layer_type' => 'search'];
        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('getProductFiltersBySearch');
        $this->aggregationsProviderMock->method('getAggregations')->willThrowException(new \Exception('down'));
        $this->loggerMock->expects($this->once())->method('error');

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            fn () => $native,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            ['search' => 'drill']
        );

        $this->assertSame($native + ['bradsearch_fallback' => true], $result);
    }

    public function testApiFailureLogsOneLineWithoutTraceAndFallsBack(): void
    {
        $args = ['search' => 'Karcher 8/1'];
        $fallback = ['items' => [], 'total_count' => 0];

        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('ProductSearch');

        $this->productsProviderMock
            ->expects($this->once())
            ->method('getSearchResults')
            ->willThrowException(new \Exception('BradSearch API returned status code: 403'));

        $this->loggerMock
            ->expects($this->once())
            ->method('error')
            ->with(
                'BradSearch API failed, falling back to default search',
                [
                    'error' => 'BradSearch API returned status code: 403',
                    'search_term' => 'Karcher 8/1',
                ]
            );

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            fn () => $fallback,
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            $args
        );

        $this->assertSame($fallback + ['bradsearch_fallback' => true], $result);
    }

    protected function setUp(): void
    {
        $this->scopeConfigMock = $this->createMock(ScopeConfigInterface::class);
        $this->storeManagerMock = $this->createMock(StoreManagerInterface::class);
        $this->productsProviderMock = $this->createMock(ProductsProvider::class);
        $this->loggerMock = $this->createMock(LoggerInterface::class);
        $this->aggregationsProviderMock = $this->createMock(AggregationsProvider::class);
        $this->fieldMock = $this->createMock(Field::class);
        $this->resolveInfoMock = $this->createMock(ResolveInfo::class);

        // Mock store manager
        $storeMock = $this->createMock(Store::class);
        $storeMock->method('getId')->willReturn(1);
        $this->storeManagerMock->method('getStore')->willReturn($storeMock);

        $this->subject = new Products(
            $this->scopeConfigMock,
            $this->storeManagerMock,
            $this->productsProviderMock,
            $this->loggerMock,
            new SearchTermFilter(),
            $this->aggregationsProviderMock,
            new SidebarFilters($this->eavWithBrandOptions())
        );
    }

    /**
     * "brand" is a select attribute with one option, id 41 labelled Bosch; anything else is free text
     */
    private function eavWithBrandOptions(): EavConfig
    {
        $source = $this->createMock(AbstractSource::class);
        $source->method('getAllOptions')->willReturn([['value' => '41', 'label' => 'Bosch']]);

        $eav = $this->createMock(EavConfig::class);
        $eav->method('getAttribute')->willReturnCallback(function ($type, $code) use ($source) {
            $attribute = $this->createMock(AbstractAttribute::class);
            $attribute->method('usesSource')->willReturn($code === 'brand');
            $attribute->method('getSource')->willReturn($source);

            return $attribute;
        });

        return $eav;
    }

    public function testShopSearchDoesNotGetAFilterValueOnlyBradSearchKnows(): void
    {
        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('ProductSearch');
        $this->productsProviderMock->method('getSearchResults')->willThrowException(new \Exception('down'));
        $seen = null;

        $this->subject->aroundResolve(
            new \stdClass(),
            function (...$call) use (&$seen) {
                $seen = $call[4];

                return ['items' => []];
            },
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            ['search' => 'drill', 'filter' => ['brand' => ['eq' => 'Bosch'], 'price' => ['from' => '10']]]
        );

        $this->assertSame(['search' => 'drill', 'filter' => ['price' => ['from' => '10']]], $seen);
    }

    public function testBradSearchDoesNotGetAShopOptionId(): void
    {
        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('ProductSearch');
        $this->productsProviderMock
            ->expects($this->once())
            ->method('getSearchResults')
            ->with('drill', 18, 1, ['brand' => ['in' => ['Makita']]], [])
            ->willReturn(['items' => []]);

        $this->subject->aroundResolve(
            new \stdClass(),
            fn () => $this->fail('Proceed should not be called'),
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            ['search' => 'drill', 'filter' => ['brand' => ['in' => ['41', 'Makita']]]]
        );
    }

    /**
     * @dataProvider pageProvider
     */
    public function testAPageTheShopSearchDoesNotHaveShowsItsLastPage(int $totalPages): void
    {
        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('ProductSearch');
        $this->productsProviderMock->method('getSearchResults')->willThrowException(new \Exception('down'));

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            function (...$call) use ($totalPages) {
                $page = $call[4]['currentPage'];
                if ($page > $totalPages) {
                    throw new GraphQlInputException(__('currentPage value %1 is too big.', [$page]));
                }

                return ['page_info' => ['current_page' => $page, 'total_pages' => $totalPages]];
            },
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            ['search' => 'drill', 'currentPage' => 9]
        );

        $this->assertSame($totalPages, $result['page_info']['current_page']);
    }

    public static function pageProvider(): array
    {
        return ['one page' => [1], 'three pages' => [3]];
    }

    /**
     * ElasticSuite does not throw past the last page: it returns no items and the right total
     *
     * @dataProvider pageProvider
     */
    public function testAnEmptyPagePastTheEndShowsTheLastPage(int $totalPages): void
    {
        $this->scopeConfigMock->method('getValue')->willReturn(true);
        $this->setOperationName('ProductSearch');
        $this->productsProviderMock->method('getSearchResults')->willThrowException(new \Exception('down'));

        $result = $this->subject->aroundResolve(
            new \stdClass(),
            function (...$call) use ($totalPages) {
                $page = $call[4]['currentPage'];

                return [
                    'items' => $page <= $totalPages ? [['id' => $page]] : [],
                    'page_info' => ['current_page' => $page, 'total_pages' => $totalPages],
                ];
            },
            $this->fieldMock,
            null,
            $this->resolveInfoMock,
            null,
            ['search' => 'drill', 'currentPage' => 9]
        );

        $this->assertSame([['id' => $totalPages]], $result['items']);
    }

    private function setOperationName(string $name): void
    {
        $this->resolveInfoMock->operation = new OperationDefinitionNode([
            'operation' => 'query',
            'name' => new NameNode(['value' => $name]),
        ]);
    }
}
