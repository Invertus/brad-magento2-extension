<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Model\ShopperDeletions;

use BradSearch\Analytics\Model\ShopperDeletions\Endpoint;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EndpointTest extends TestCase
{
    /** @var LoggerInterface&MockObject */
    private $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function endpoint(?string $webhookUrl, ?string $encryptedToken): Endpoint
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['bradsearch_search/sync/webhook_url', 'store', 5, $webhookUrl],
            ['bradsearch_search/sync/secure_token', 'store', 5, $encryptedToken],
        ]);

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(function (string $value) {
            return str_replace('encrypted:', '', $value);
        });

        return new Endpoint($scopeConfig, $encryptor, $this->logger);
    }

    /**
     * @dataProvider webhookUrls
     */
    public function testTheDeletionUrlReplacesTheLastPathSegment(string $webhookUrl, ?string $expected): void
    {
        $this->assertSame($expected, $this->endpoint(null, null)->deletionUrl($webhookUrl));
    }

    public static function webhookUrls(): array
    {
        return [
            'plain' => ['https://app.example.com/api/plugin/magento/products-changed', 'https://app.example.com/api/plugin/magento/shopper-deletions'],
            'trailing slash' => ['https://app.example.com/api/plugin/magento/products-changed/', 'https://app.example.com/api/plugin/magento/shopper-deletions'],
            'other path' => ['https://app.example.com/api/plugin/magento/webhook', null],
            'segment in the middle' => ['https://app.example.com/products-changed/v2', null],
            'part of a longer segment' => ['https://app.example.com/api/my-products-changed', null],
            'query string' => ['https://app.example.com/api/plugin/magento/products-changed?x=1', null],
        ];
    }

    public function testAStoreWithUrlAndTokenGetsTheDeletionUrlAndTheDecryptedToken(): void
    {
        $this->assertSame(
            ['url' => 'https://app.example.com/api/plugin/magento/shopper-deletions', 'token' => 'token-a'],
            $this->endpoint('https://app.example.com/api/plugin/magento/products-changed', 'encrypted:token-a')->forStore(5)
        );
    }

    public function testAStoreWithoutUrlOrTokenHasNoEndpointAndLogsTheStoreAtDebug(): void
    {
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->exactly(2))->method('debug')->with($this->stringContains('not set'), ['store_id' => 5]);

        $this->assertNull($this->endpoint(null, 'encrypted:token-a')->forStore(5));
        $this->assertNull($this->endpoint('https://app.example.com/api/plugin/magento/products-changed', null)->forStore(5));
    }

    public function testATokenThatDecryptsToNothingIsSkippedWithAWarning(): void
    {
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('cannot be decrypted'), ['store_id' => 5]);

        $this->assertNull($this->endpoint('https://app.example.com/api/plugin/magento/products-changed', 'encrypted:')->forStore(5));
    }

    public function testAnUnexpectedWebhookUrlIsSkippedWithAWarningThatHasNoToken(): void
    {
        $this->logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(function (array $context) {
                return strpos((string) json_encode($context), 'token-a') === false;
            })
        );

        $this->assertNull($this->endpoint('https://app.example.com/api/plugin/magento/webhook', 'encrypted:token-a')->forStore(5));
    }
}
