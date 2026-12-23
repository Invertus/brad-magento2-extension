<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Api;

use BradSearch\SearchGraphQl\Model\Api\CircuitBreaker;
use BradSearch\SearchGraphQl\Model\Api\Client;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ClientTest extends TestCase
{
    private Client $subject;
    private Curl&MockObject $curlMock;
    private CircuitBreaker&MockObject $breakerMock;
    private bool $breakerAllows = true;
    private ScopeConfigInterface&MockObject $scopeConfigMock;
    private StoreManagerInterface&MockObject $storeManagerMock;
    private LoggerInterface&MockObject $loggerMock;

    /**
     * Test successful API search request
     */
    public function testSearchSuccess(): void
    {
        $searchTerm = 'laptop';
        $pageSize = 20;
        $currentPage = 1;
        $apiResponse = ['documents' => [['id' => '123']], 'total' => 100];

        // Mock configuration
        $this->setupConfigMocks('https://api.example.com/search', 'test-token-123');

        // Mock successful curl response
        $this->curlMock->expects($this->exactly(3))->method('addHeader'); // Accept, Accept-Language, User-Agent
        $this->curlMock->expects($this->exactly(2))->method('setOption'); // TIMEOUT and CONNECTTIMEOUT
        $this->curlMock->expects($this->once())->method('get');
        $this->curlMock->expects($this->once())->method('getStatus')->willReturn(200);
        $this->curlMock->expects($this->once())->method('getBody')->willReturn(json_encode($apiResponse));

        $result = $this->subject->search($searchTerm, $pageSize, $currentPage);

        $this->assertSame($apiResponse, $result);
    }

    /**
     * Test the module identifies itself so edge bot filters do not treat it as an anonymous crawler
     */
    public function testSearchSendsUserAgentHeader(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');

        $headers = [];
        $this->curlMock->method('addHeader')->willReturnCallback(
            function (string $name, string $value) use (&$headers) {
                $headers[$name] = $value;
            }
        );
        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn('{}');

        $this->subject->search('test');

        $this->assertArrayHasKey('User-Agent', $headers);
        $this->assertMatchesRegularExpression('~^BradSearch-Magento2/\S+$~', $headers['User-Agent']);
    }

    /**
     * Test the engine's request correlation id (response header, any letter case) is returned with the data
     *
     * @dataProvider correlationIdHeaderDataProvider
     */
    public function testSearchReturnsCorrelationIdFromResponseHeader(array $headers, ?string $expected): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn(json_encode(['documents' => [], 'total' => 0]));
        $this->curlMock->method('getHeaders')->willReturn($headers);

        $result = $this->subject->search('test');

        $this->assertSame($expected, $result[Client::RESPONSE_CORRELATION_ID] ?? null);
    }

    /**
     * Data provider for correlation id response headers
     */
    public static function correlationIdHeaderDataProvider(): array
    {
        return [
            'as the engine names it' => [['X-Request-Correlation-ID' => 'abc-123'], 'abc-123'],
            'Go canonical case' => [['Content-Type' => 'application/json', 'X-Request-Correlation-Id' => 'abc-123'], 'abc-123'],
            'missing' => [['Content-Type' => 'application/json'], null],
            'empty' => [['X-Request-Correlation-ID' => ''], null],
        ];
    }

    /**
     * Test a failed request is not logged here; the plugin owns the single error line
     */
    public function testSearchFailureIsNotLoggedAsError(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');

        $this->curlMock->method('getStatus')->willReturn(403);
        $this->curlMock->method('getBody')->willReturn('Forbidden');

        $this->loggerMock->expects($this->never())->method('error');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('BradSearch API returned status code: 403');

        $this->subject->search('test');
    }

    /**
     * Test API request with non-200 status code
     */
    public function testSearchWithErrorStatusCode(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');

        $this->curlMock->method('getStatus')->willReturn(500);
        $this->curlMock->method('getBody')->willReturn('Internal Server Error');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('BradSearch API returned status code: 500');

        $this->subject->search('test');
    }

    /**
     * A down API is noticed within two seconds; a slow answer still gets its 10 seconds
     */
    public function testGivesUpConnectingAfterTwoSeconds(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');
        $options = [];
        $this->curlMock->method('setOption')->willReturnCallback(function ($name, $value) use (&$options): void {
            $options[$name] = $value;
        });
        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn('{}');

        $this->subject->search('test');

        // 2 s, not 1: a lost first packet of a connection is sent again after 1 s
        $this->assertSame(2, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(10, $options[CURLOPT_TIMEOUT]);
    }

    public function testDoesNotCallTheApiWhileTheBreakerIsOpen(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');
        $this->breakerAllows = false;
        $this->curlMock->expects($this->never())->method('get');

        $this->expectException(\Exception::class);

        $this->subject->search('test');
    }

    public function testNoAnswerCountsAsAFailure(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');
        $this->curlMock->method('get')->willThrowException(new \Exception('Operation timed out'));
        $this->breakerMock->expects($this->once())->method('recordFailure')->with('https://api.example.com/search');

        $this->expectExceptionMessage('Operation timed out');

        $this->subject->search('test');
    }

    /**
     * @dataProvider answerProvider
     */
    public function testOnlyAServerErrorOrARefusalToServeCountsAsAFailure(int $status, int $failures): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');
        $this->curlMock->method('getStatus')->willReturn($status);
        $this->curlMock->method('getBody')->willReturn('{}');
        $this->breakerMock->expects($this->exactly($failures))->method('recordFailure');
        $this->breakerMock->expects($this->exactly(1 - $failures))->method('recordSuccess');

        try {
            $this->subject->search('test');
        } catch (\Exception $e) {
            $this->assertNotSame(200, $status);
        }
    }

    public static function answerProvider(): array
    {
        return [[200, 0], [400, 0], [403, 0], [429, 1], [500, 1], [503, 1]];
    }

    /**
     * Store views and shops call the same URL, each with its own key
     */
    public function testOneStoreKeysFailuresDoNotStopAnotherStore(): void
    {
        $url = 'https://api.example.com/search';
        $token = 'key-of-store-a';
        $this->scopeConfigMock->method('getValue')->willReturnCallback(function (string $path) use ($url, &$token) {
            return $path === 'bradsearch_search/general/api_key' ? $token : $url;
        });
        $cache = [];
        $cacheMock = $this->createMock(CacheInterface::class);
        $cacheMock->method('load')->willReturnCallback(function (string $id) use (&$cache) {
            return $cache[$id] ?? false;
        });
        $cacheMock->method('save')->willReturnCallback(function (string $data, string $id) use (&$cache) {
            $cache[$id] = $data;

            return true;
        });
        $subject = new Client(
            $this->curlMock,
            $this->scopeConfigMock,
            $this->storeManagerMock,
            $this->loggerMock,
            new CircuitBreaker($cacheMock, $this->loggerMock)
        );
        $this->curlMock->method('getStatus')->willReturnCallback(function () use (&$token) {
            return $token === 'key-of-store-a' ? 500 : 200;
        });
        $this->curlMock->method('getBody')->willReturn('{"total": 1}');
        for ($i = 0; $i < 3; $i++) {
            try {
                $subject->search('test');
            } catch (\Exception $e) {
                $this->assertStringContainsString('500', $e->getMessage());
            }
        }

        $token = 'key-of-store-b';

        $this->assertSame(['total' => 1], $subject->search('test'));
    }

    /**
     * Test API request with invalid JSON response
     */
    public function testSearchWithInvalidJson(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', 'test-token');

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn('Invalid JSON {{{');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/Failed to decode BradSearch API response/');

        $this->subject->search('test');
    }

    /**
     * Test API request with missing configuration
     */
    public function testSearchWithMissingApiUrl(): void
    {
        $this->setupConfigMocks('', 'test-token');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('BradSearch API URL or token not configured');

        $this->subject->search('test');
    }

    /**
     * Test API request with missing token
     */
    public function testSearchWithMissingToken(): void
    {
        $this->setupConfigMocks('https://api.example.com/search', '');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('BradSearch API URL or token not configured');

        $this->subject->search('test');
    }

    /**
     * Test search with filters and sort parameters
     */
    public function testSearchWithFiltersAndSort(): void
    {
        $filters = [
            'color' => ['eq' => 'red'],
            'price' => ['from' => '100', 'to' => '500'],
            'size' => ['in' => ['M', 'L']],
        ];
        $sort = ['price' => 'ASC'];

        $this->setupConfigMocks('https://api.example.com/search', 'token');

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn(json_encode(['documents' => [], 'total' => 0]));

        // Verify that get() is called with URL containing filter parameters
        $this->curlMock->expects($this->once())
            ->method('get')
            ->with($this->callback(function ($url) {
                // URL encode the brackets for matching
                // Check that filters are properly formatted in URL
                $hasColor = strpos($url, 'color') !== false && strpos($url, 'red') !== false;
                $hasPriceFrom = strpos($url, 'price') !== false && strpos($url, '100') !== false;
                $hasPriceTo = strpos($url, 'price') !== false && strpos($url, '500') !== false;
                $hasSort = strpos($url, 'sortby=price') !== false;
                $hasOrder = strpos($url, 'order=asc') !== false;

                return $hasColor && $hasPriceFrom && $hasPriceTo && $hasSort && $hasOrder;
            }));

        $this->subject->search('test', 18, 1, $filters, $sort);
    }

    /**
     * Test fetchFacets success
     */
    public function testFetchFacetsSuccess(): void
    {
        $searchTerm = 'laptop';
        $facetsResponse = ['facets' => [['name' => 'color', 'values' => ['red', 'blue']]]];

        // Mock facets API URL
        $this->scopeConfigMock
            ->method('getValue')
            ->willReturnMap([
                ['bradsearch_search/general/facets_api_url', 'store', 1, 'https://api.example.com/facets'],
                ['bradsearch_search/general/api_key', 'store', 1, 'test-token'],
            ]);

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn(json_encode($facetsResponse));

        $result = $this->subject->fetchFacets($searchTerm);

        $this->assertSame($facetsResponse, $result);
    }

    /**
     * Test fetchFacets with v1 URL sends filters in attributes[code][idx] format
     */
    public function testFetchFacetsWithV1Filters(): void
    {
        $filters = [
            'brand' => ['eq' => 'Bosch'],
            'price' => ['from' => '50', 'to' => '200'],
            'color' => ['in' => ['Red', 'Blue']],
            'category_id' => ['eq' => '42'], // excluded filter
        ];

        $this->scopeConfigMock
            ->method('getValue')
            ->willReturnMap([
                ['bradsearch_search/general/facets_api_url', 'store', 1, 'https://api.example.com/api/v1/verkter-lt/aggregations'],
                ['bradsearch_search/general/api_key', 'store', 1, 'test-token'],
                ['general/locale/code', 'store', 1, 'lt-LT'],
            ]);

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn(json_encode(['facets' => ['attributes' => []]]));

        $this->curlMock->expects($this->once())
            ->method('get')
            ->with($this->callback(function ($url) {
                // V1 format: attributes[code][idx]
                $hasBrand = str_contains($url, urlencode('attributes[brand][0]') . '=Bosch');
                $hasPriceFrom = str_contains($url, urlencode('attributes[price][from]') . '=50');
                $hasPriceTo = str_contains($url, urlencode('attributes[price][to]') . '=200');
                $hasColor0 = str_contains($url, urlencode('attributes[color][0]') . '=Red');
                $hasColor1 = str_contains($url, urlencode('attributes[color][1]') . '=Blue');
                // Excluded filter should NOT be present
                $noCategoryId = !str_contains($url, 'category_id');

                return $hasBrand && $hasPriceFrom && $hasPriceTo && $hasColor0 && $hasColor1 && $noCategoryId;
            }));

        $this->subject->fetchFacets('drill', $filters);
    }

    /**
     * Test fetchFacets with v2 URL sends filters in flat format
     */
    public function testFetchFacetsWithV2Filters(): void
    {
        $filters = [
            'brand' => ['eq' => 'Bosch'],
            'price' => ['from' => '50', 'to' => '200'],
            'color' => ['in' => ['Red', 'Blue']],
            'show_out_of_stock' => ['eq' => '1'], // excluded filter
        ];

        $this->scopeConfigMock
            ->method('getValue')
            ->willReturnMap([
                ['bradsearch_search/general/facets_api_url', 'store', 1, 'https://api.example.com/api/v2/aggregations'],
                ['bradsearch_search/general/api_key', 'store', 1, 'test-token'],
                ['general/locale/code', 'store', 1, 'lt-LT'],
            ]);

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn(json_encode(['facets' => []]));

        $this->curlMock->expects($this->once())
            ->method('get')
            ->with($this->callback(function ($url) {
                // V2 format: flat params
                $hasBrand = str_contains($url, urlencode('brand[0]') . '=Bosch');
                $hasPriceMin = str_contains($url, 'price_min=50');
                $hasPriceMax = str_contains($url, 'price_max=200');
                $hasColor0 = str_contains($url, urlencode('color[0]') . '=Red');
                $hasColor1 = str_contains($url, urlencode('color[1]') . '=Blue');
                // Excluded filter should NOT be present
                $noOutOfStock = !str_contains($url, 'show_out_of_stock');
                // Should NOT use attributes[] wrapper
                $noAttributes = !str_contains($url, 'attributes');

                return $hasBrand && $hasPriceMin && $hasPriceMax && $hasColor0 && $hasColor1 && $noOutOfStock && $noAttributes;
            }));

        $this->subject->fetchFacets('drill', $filters);
    }

    /**
     * Test fetchFacets without filters sends only token and q
     */
    public function testFetchFacetsWithoutFilters(): void
    {
        $this->scopeConfigMock
            ->method('getValue')
            ->willReturnMap([
                ['bradsearch_search/general/facets_api_url', 'store', 1, 'https://api.example.com/api/v2/aggregations'],
                ['bradsearch_search/general/api_key', 'store', 1, 'test-token'],
                ['general/locale/code', 'store', 1, 'en-US'],
            ]);

        $this->curlMock->method('getStatus')->willReturn(200);
        $this->curlMock->method('getBody')->willReturn(json_encode(['facets' => []]));

        $this->curlMock->expects($this->once())
            ->method('get')
            ->with($this->callback(function ($url) {
                $parsed = parse_url($url);
                parse_str($parsed['query'] ?? '', $params);
                // Should only have token and q
                return count($params) === 2
                    && isset($params['token'])
                    && isset($params['q'])
                    && $params['q'] === 'laptop';
            }));

        $this->subject->fetchFacets('laptop');
    }

    /**
     * Test fetchFacets with missing configuration
     */
    public function testFetchFacetsWithMissingConfig(): void
    {
        $this->scopeConfigMock
            ->method('getValue')
            ->willReturn('');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('BradSearch Facets API URL or token not configured');

        $this->subject->fetchFacets('test');
    }

    /**
     * Helper to setup config mocks
     */
    private function setupConfigMocks(string $apiUrl, string $token): void
    {
        $this->scopeConfigMock
            ->method('getValue')
            ->willReturnMap([
                ['bradsearch_search/general/api_url', 'store', 1, $apiUrl],
                ['bradsearch_search/general/api_key', 'store', 1, $token],
                ['general/locale/code', 'store', 1, 'en-US'],
            ]);
    }

    protected function setUp(): void
    {
        $this->curlMock = $this->createMock(Curl::class);
        $this->breakerMock = $this->createMock(CircuitBreaker::class);
        $this->breakerMock->method('allows')->willReturnCallback(fn () => $this->breakerAllows);
        $this->scopeConfigMock = $this->createMock(ScopeConfigInterface::class);
        $this->storeManagerMock = $this->createMock(StoreManagerInterface::class);
        $this->loggerMock = $this->createMock(LoggerInterface::class);

        // Mock store
        $storeMock = $this->createMock(Store::class);
        $storeMock->method('getId')->willReturn(1);
        $this->storeManagerMock->method('getStore')->willReturn($storeMock);

        $this->subject = new Client(
            $this->curlMock,
            $this->scopeConfigMock,
            $this->storeManagerMock,
            $this->loggerMock,
            $this->breakerMock
        );
    }
}
