<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Api;

use BradSearch\SearchGraphQl\Model\Api\Auth\ApiKeyValidator;
use BradSearch\SearchGraphQl\Model\Api\KeyCheck;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class KeyCheckTest extends TestCase
{
    private const KEY_A = 'header.payload.signature-aaaa';
    private const KEY_B = 'header.payload.signature-bbbb';
    private const DASHBOARD = 'https://dashboard.example.com';

    /**
     * @var Curl|MockObject
     */
    private $curl;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var array<int, string> The keys as saved, by store view
     */
    private array $savedKeys = [];

    /**
     * @var array<int, bool>
     */
    private array $endpointEnabled = [];

    /**
     * @var string[] The Authorization header of every call
     */
    private array $sentKeys = [];

    protected function setUp(): void
    {
        $this->curl = $this->createMock(Curl::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->curl->method('addHeader')->willReturnCallback(function ($name, $value): void {
            if ($name === 'Authorization') {
                $this->sentKeys[] = $value;
            }
        });
    }

    public function testSendsTheDecryptedKeyOfEachStoreView(): void
    {
        $this->savedKeys = [1 => 'encrypted:' . self::KEY_A, 2 => 'encrypted:' . self::KEY_B];
        $this->answer(200, '{"status":"ok","setup_finished":false}');
        $this->curl->expects($this->exactly(2))
            ->method('get')
            ->with(self::DASHBOARD . '/api/plugin/magento/health');

        $results = $this->check();

        $this->assertSame(['Bearer ' . self::KEY_A, 'Bearer ' . self::KEY_B], $this->sentKeys);
        $this->assertSame(['aaaa', 'bbbb'], array_column($results, 'last4'));
        $this->assertSame([['View 1 (view_1)'], ['View 2 (view_2)']], array_column($results, 'store_views'));
    }

    public function testStoreViewsWithTheSameKeyAreOneCall(): void
    {
        $this->savedKeys = [1 => 'encrypted:' . self::KEY_A, 2 => 'encrypted:' . self::KEY_A, 3 => ''];
        $this->endpointEnabled = [2 => false];
        $this->answer(200, '{"status":"ok"}');
        $this->curl->expects($this->once())->method('get');

        $results = $this->check();

        $this->assertSame(['connected', 'no_key'], array_column($results, 'state'));
        $this->assertSame(['View 1 (view_1)', 'View 2 (view_2)'], $results[0]['store_views']);
        $this->assertSame(['View 2 (view_2)'], $results[0]['endpoint_off']);
    }

    /**
     * @dataProvider answers
     */
    public function testAnswerToState(int $status, string $body, string $state, ?bool $isFinished, string $url): void
    {
        $this->savedKeys = [1 => 'encrypted:' . self::KEY_A];
        $this->answer($status, $body);

        $result = $this->check()[0];

        $this->assertSame($state, $result['state']);
        $this->assertSame($isFinished, $result['setup_finished']);
        $this->assertSame($url, $result['dashboard_url']);
    }

    /**
     * @return array<string, array{int, string, string, ?bool, string}>
     */
    public static function answers(): array
    {
        $url = 'https://other.example.com/onboarding';
        $ok = '{"status":"ok","application_id":"a","user_id":"u"';

        return [
            'not finished' => [
                200, $ok . ',"setup_finished":false,"dashboard_url":"' . $url . '"}', 'connected', false, $url,
            ],
            'finished' => [
                200, $ok . ',"setup_finished":true,"dashboard_url":"' . $url . '"}', 'connected', true, $url,
            ],
            'older server' => [200, $ok . '}', 'connected', null, self::DASHBOARD],
            'link that is not http' => [
                200, $ok . ',"dashboard_url":"javascript:alert(1)"}', 'connected', null, self::DASHBOARD,
            ],
            'refused key' => [401, '{"error":"Invalid"}', 'invalid_key', null, self::DASHBOARD],
            'too many' => [429, '{"error":"Too many"}', 'too_many_attempts', null, self::DASHBOARD],
            'server error' => [500, '', 'unreachable', null, self::DASHBOARD],
            'maintenance page' => [200, '<html></html>', 'unreachable', null, self::DASHBOARD],
        ];
    }

    public function testNoAnswerIsNotAWrongKeyAndStopsFurtherCalls(): void
    {
        $this->savedKeys = [1 => 'encrypted:' . self::KEY_A, 2 => 'encrypted:' . self::KEY_B];
        $this->curl->expects($this->once())
            ->method('get')
            ->willThrowException(new \Exception('Operation timed out'));

        $this->assertSame(['unreachable', 'unreachable'], array_column($this->check(), 'state'));
    }

    public function testTheKeyIsNotInTheResultOrTheLog(): void
    {
        $this->savedKeys = [1 => 'encrypted:' . self::KEY_A, 2 => 'encrypted:short'];
        $this->answer(500, '');
        $logged = [];
        $this->logger->method('warning')->willReturnCallback(function (...$args) use (&$logged): void {
            $logged[] = $args;
        });

        $output = json_encode([$this->check(), $logged]);

        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString(self::KEY_A, $output);
        $this->assertStringNotContainsString('hort', $output);
    }

    public function testAKeyThatCannotBeDecryptedIsNotSent(): void
    {
        $this->savedKeys = [1 => "encrypted:\x8f\r\nX-Injected: 1"];
        $this->curl->expects($this->never())->method('get');

        $result = $this->check()[0];

        $this->assertSame('invalid_key', $result['state']);
        $this->assertSame('', $result['last4']);
    }

    private function answer(int $status, string $body): void
    {
        $this->curl->method('getStatus')->willReturn($status);
        $this->curl->method('getBody')->willReturn($body);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function check(): array
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path, $scope = 'default', $id = null) {
            return $path === 'bradsearch_search/general/dashboard_url' ? self::DASHBOARD . '/' : $this->savedKeys[$id];
        });
        $scopeConfig->method('isSetFlag')->willReturnCallback(function ($path, $scope, $id): bool {
            return $this->endpointEnabled[$id] ?? true;
        });
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(function ($value): string {
            return substr($value, strlen('encrypted:'));
        });
        $validator = new ApiKeyValidator($this->createMock(Http::class), $scopeConfig, $encryptor, $this->logger);

        $stores = [];
        foreach (array_keys($this->savedKeys) as $id) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getName')->willReturn('View ' . $id);
            $store->method('getCode')->willReturn('view_' . $id);
            $stores[] = $store;
        }

        return (new KeyCheck($validator, $scopeConfig, $this->curl, $this->logger))->check($stores);
    }
}
