<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\WebhookNotifier;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class WebhookNotifierTest extends TestCase
{
    /** @var Curl&MockObject */
    private $curl;

    /** @var array<string, string> */
    private array $headers = [];

    private int $status = 200;

    /** @var array<string, string> Of the answer */
    private array $answerHeaders = [];

    protected function setUp(): void
    {
        $this->curl = $this->createMock(Curl::class);
        $this->curl->method('addHeader')->willReturnCallback(function (string $name, string $value): void {
            $this->headers[$name] = $value;
        });
        $this->curl->method('getStatus')->willReturnCallback(function (): int {
            return $this->status;
        });
        $this->curl->method('getBody')->willReturn('{}');
        $this->curl->method('getHeaders')->willReturnCallback(function (): array {
            return $this->answerHeaders;
        });
    }

    public function testAFilteredPushSaysSo(): void
    {
        $this->notifier()->notify([11], 1, 500, true);

        $this->assertSame('1', $this->headers['X-BradSearch-Changes-Only']);
    }

    public function testAnUnfilteredPushAfterAFilteredOneClearsTheFlag(): void
    {
        $notifier = $this->notifier();
        $notifier->notify([11], 1, 500, true);
        $notifier->notify([10, 11, 12], 1, 501);

        $this->assertSame('0', $this->headers['X-BradSearch-Changes-Only']);
    }

    public function testStoreViewsWithOneWebhookAndTokenHaveOneDestination(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static function (string $path, string $scope, int $storeId) {
            return substr($path, -11) === 'webhook_url' ? 'https://brad.example' : ($storeId === 3 ? 'token-b' : 'token-a');
        });
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnArgument(0);
        $notifier = new WebhookNotifier($this->curl, $config, $encryptor, new NullLogger());

        $this->assertSame($notifier->destination(1), $notifier->destination(2));
        $this->assertNotSame($notifier->destination(1), $notifier->destination(3));
    }

    /**
     * The catalog check waits for BradSearch to read a batch unless it certainly will not.
     */
    public function testOnlyAnAnswerOf4xxOrNoConnectionIsARefusal(): void
    {
        $notifier = $this->notifier();
        foreach ([401 => true, 429 => true, 500 => false, 504 => false, 200 => false] as $status => $refused) {
            $this->status = $status;
            $this->assertSame($status === 200, $notifier->notify([11], 1, 500, true));
            $this->assertSame($refused, $notifier->wasRefused(), (string)$status);
        }
        // No webhook URL in store view 2.
        $notifier->notify([11], 2, 500, true);
        $this->assertTrue($notifier->wasRefused());
    }

    /**
     * BradSearch limits how often a store is told of changes. Its Retry-After says when to push again; seconds or a
     * date, under any letter case; a minute when it is missing, the window the limit counts in.
     */
    public function testA429SaysHowLongToWait(): void
    {
        $notifier = $this->notifier();
        $this->status = 429;
        foreach ([
            ['Retry-After' => '30'],
            ['retry-after' => '30'],
            ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 30) . ' GMT'],
        ] as $headers) {
            $this->answerHeaders = $headers;
            $this->assertFalse($notifier->notify([11], 1, 500, true));
            $this->assertEqualsWithDelta(30, $notifier->rateLimitWait(), 1, json_encode($headers));
        }
        $this->answerHeaders = [];
        $notifier->notify([11], 1, 500, true);
        $this->assertSame(60, $notifier->rateLimitWait());
        $this->answerHeaders = ['Retry-After' => 'soon'];
        $notifier->notify([11], 1, 500, true);
        $this->assertSame(60, $notifier->rateLimitWait());

        foreach ([200, 401, 503] as $status) {
            $this->status = $status;
            $this->answerHeaders = ['Retry-After' => '30'];
            $notifier->notify([11], 1, 500, true);
            $this->assertNull($notifier->rateLimitWait(), (string)$status);
        }
    }

    /**
     * @dataProvider connectionErrors
     */
    public function testAConnectionErrorIsARefusalOnlyWhenNothingWasSent(string $message, bool $refused): void
    {
        $this->curl->method('post')->willThrowException(new \Exception($message));
        $notifier = $this->notifier();

        $this->assertFalse($notifier->notify([11], 1, 500, true));
        $this->assertSame($refused, $notifier->wasRefused());
    }

    /**
     * @return array<int, array{0: string, 1: bool}>
     */
    public static function connectionErrors(): array
    {
        return [
            ['Could not resolve host: brad.example', true],
            ['Failed to connect to brad.example port 443 after 2 ms: Connection refused', true],
            ['Operation timed out after 30001 milliseconds with 0 bytes received', false],
            ['Recv failure: Connection reset by peer', false],
        ];
    }

    private function notifier(): WebhookNotifier
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            ['bradsearch_search/sync/webhook_url', 'store', 1, 'https://brad.example/api/plugin/magento/products-changed'],
            ['bradsearch_search/sync/secure_token', 'store', 1, null],
        ]);

        return new WebhookNotifier($this->curl, $config, $this->createMock(EncryptorInterface::class), new NullLogger());
    }
}
