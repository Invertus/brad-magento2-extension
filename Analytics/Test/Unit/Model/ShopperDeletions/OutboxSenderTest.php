<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Model\ShopperDeletions;

use BradSearch\Analytics\Model\OrderEvents\RetryPolicy;
use BradSearch\Analytics\Model\ShopperDeletions\Endpoint;
use BradSearch\Analytics\Model\ShopperDeletions\Outbox;
use BradSearch\Analytics\Model\ShopperDeletions\OutboxSender;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OutboxSenderTest extends TestCase
{
    private const NOW = 1793362993;
    private const URL = 'https://app.example.com/api/plugin/magento/shopper-deletions';

    /** @var Outbox&MockObject */
    private $outbox;

    /** @var Endpoint&MockObject */
    private $endpoint;

    /** @var Curl&MockObject */
    private $curl;

    /** @var LockManagerInterface&MockObject */
    private $lockManager;

    /** @var LoggerInterface&MockObject */
    private $logger;

    protected function setUp(): void
    {
        $this->outbox = $this->createMock(Outbox::class);
        $this->endpoint = $this->createMock(Endpoint::class);
        $this->curl = $this->createMock(Curl::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * @param array{url: string, token: string}|null $target
     */
    private function sender(?array $target = ['url' => self::URL, 'token' => 'token-a']): OutboxSender
    {
        $this->endpoint->method('forStore')->with(5)->willReturn($target);
        $curlFactory = $this->createMock(CurlFactory::class);
        $curlFactory->method('create')->willReturn($this->curl);

        return new OutboxSender($this->outbox, $this->endpoint, $curlFactory, $this->lockManager, new RetryPolicy(), $this->logger, function () {
            return self::NOW;
        });
    }

    /**
     * @param int $attempts attempts made before this run
     * @param int[] $orderIds
     */
    private function row(int $id, int $attempts = 0, array $orderIds = [], int $chunksSent = 0): array
    {
        return ['entity_id' => $id, 'customer_id' => 100 + $id, 'store_id' => 5, 'order_ids' => $orderIds, 'attempts' => $attempts, 'chunks_sent' => $chunksSent, 'lease' => 'lease-' . $id];
    }

    /**
     * @return \ArrayObject<int, array<string, mixed>> the decoded body of each post
     */
    private function recordPosts(): \ArrayObject
    {
        $bodies = new \ArrayObject();
        $this->curl->method('post')->willReturnCallback(function (string $url, string $body) use ($bodies) {
            $this->assertSame(self::URL, $url);
            $bodies[] = json_decode($body, true);
        });

        return $bodies;
    }

    private function utc(int $offset): string
    {
        return gmdate('Y-m-d H:i:s', self::NOW + $offset);
    }

    public function testPostsTheCustomerIdWithTheStoreTokenAndMarksItSent(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), null);
        $this->curl->method('getStatus')->willReturn(202);
        $headers = [];
        $this->curl->method('addHeader')->willReturnCallback(function ($name, $value) use (&$headers) {
            $headers[$name] = $value;
        });
        $options = [];
        $this->curl->method('setOption')->willReturnCallback(function ($name, $value) use (&$options) {
            $options[$name] = $value;
        });
        $this->curl->expects($this->once())->method('post')->with(self::URL, '{"customer_id":"101"}');
        $this->outbox->expects($this->once())->method('markSent')->with(1, 'lease-1', 1, $this->utc(0));

        $this->assertSame(['sent' => 1, 'retry' => 0, 'failed' => 0, 'throttled' => 0], $this->sender()->sendDue(20));
        $this->assertSame(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'Authorization' => 'Bearer token-a'],
            $headers
        );
        $this->assertSame(10, $options[CURLOPT_TIMEOUT]);
        $this->assertSame(5, $options[CURLOPT_CONNECTTIMEOUT]);
    }

    public function testOrderIdsGoInRequestsOfAHundredEachWithTheCustomerId(): void
    {
        $orderIds = range(1, 250);
        $this->endpoint->expects($this->once())->method('forStore')->with(5)->willReturn(['url' => self::URL, 'token' => 'token-a']);
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1, 0, $orderIds), null);
        $this->curl->method('getStatus')->willReturn(202);
        $bodies = $this->recordPosts();
        $this->outbox->expects($this->once())->method('markSent')->with(1, 'lease-1', 1, $this->utc(0));

        $this->sender()->sendDue(20);

        $this->assertSame([
            ['customer_id' => '101', 'order_ids' => range(1, 100)],
            ['customer_id' => '101', 'order_ids' => range(101, 200)],
            ['customer_id' => '101', 'order_ids' => range(201, 250)],
        ], $bodies->getArrayCopy());
    }

    public function testAFailedChunkStopsTheRowAndKeepsTheChunksAlreadyAccepted(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1, 0, range(1, 150)), null);
        $this->curl->method('getStatus')->willReturnOnConsecutiveCalls(202, 503);
        $bodies = $this->recordPosts();
        $this->outbox->expects($this->never())->method('markSent');
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 1, 1, $this->utc(60), 'HTTP 503', $this->utc(0));

        $this->assertSame(['sent' => 0, 'retry' => 1, 'failed' => 0, 'throttled' => 0], $this->sender()->sendDue(20));
        $this->assertCount(2, $bodies);
    }

    public function testAThrottledChunkKeepsTheAttemptAndStopsTheRun(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1, 0, range(1, 150)), $this->row(2));
        $this->curl->method('getStatus')->willReturnOnConsecutiveCalls(202, 429);
        $bodies = $this->recordPosts();
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 0, 1, $this->utc(60), 'HTTP 429', $this->utc(0));

        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 0, 'throttled' => 1], $this->sender()->sendDue(20));
        $this->assertCount(2, $bodies);
    }

    public function testAThrottledRowResumesAtTheFirstChunkNotAccepted(): void
    {
        $orderIds = range(1, 350);
        $saved = null;
        $this->outbox->method('retryLater')->willReturnCallback(function (int $id, string $lease, int $attempts, int $chunksSent) use (&$saved) {
            $saved = [$attempts, $chunksSent];
        });
        $claims = 0;
        $this->outbox->method('claimNext')->willReturnCallback(function () use (&$claims, &$saved, $orderIds) {
            $claims++;
            if ($claims === 1) {
                return $this->row(1, 0, $orderIds);
            }

            return $claims === 2 ? $this->row(1, $saved[0], $orderIds, $saved[1]) : null;
        });
        $this->curl->method('getStatus')->willReturnOnConsecutiveCalls(202, 202, 429, 202, 202);
        $bodies = $this->recordPosts();
        $this->outbox->expects($this->once())->method('markSent')->with(1, 'lease-1', 1, $this->utc(0));

        $sender = $this->sender();
        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 0, 'throttled' => 1], $sender->sendDue(20));
        $this->assertSame([0, 2], $saved);
        $this->assertSame(['sent' => 1, 'retry' => 0, 'failed' => 0, 'throttled' => 0], $sender->sendDue(20));

        $this->assertSame([1, 101, 201, 201, 301], array_map(function (array $body) {
            return $body['order_ids'][0];
        }, $bodies->getArrayCopy()));
    }

    public function testRetriesAfterPartialProgressStillEndAtTheLastAttempt(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1, 6, range(1, 250), 1), null);
        $this->curl->method('getStatus')->willReturnOnConsecutiveCalls(202, 503);
        $bodies = $this->recordPosts();
        $this->outbox->expects($this->once())->method('markFailed')->with(1, 'lease-1', 7, 'HTTP 503', $this->utc(0));
        $this->outbox->expects($this->never())->method('retryLater');

        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 1, 'throttled' => 0], $this->sender()->sendDue(20));
        $this->assertSame([101, 201], array_map(function (array $body) {
            return $body['order_ids'][0];
        }, $bodies->getArrayCopy()));
    }

    public function testANon2xxIsTriedAgainAfterAMinuteAndTheRunGoesOn(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), $this->row(2), null);
        $this->curl->method('getStatus')->willReturnOnConsecutiveCalls(503, 200);
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 1, 0, $this->utc(60), 'HTTP 503', $this->utc(0));
        $this->outbox->expects($this->once())->method('markSent')->with(2, 'lease-2', 1, $this->utc(0));

        $this->assertSame(['sent' => 1, 'retry' => 1, 'failed' => 0, 'throttled' => 0], $this->sender()->sendDue(20));
    }

    public function testA429WaitsAMinuteWithoutUsingAnAttemptAndStopsTheRun(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1, 2), $this->row(2));
        $this->curl->method('getStatus')->willReturn(429);
        $this->curl->expects($this->once())->method('post');
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 2, 0, $this->utc(60), 'HTTP 429', $this->utc(0));

        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 0, 'throttled' => 1], $this->sender()->sendDue(20));
    }

    public function testATimeoutIsTriedAgain(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), null);
        $this->curl->method('post')->willThrowException(new \Exception('Operation timed out after 30001 milliseconds'));
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 1, 0, $this->utc(60), $this->stringContains('timed out'), $this->utc(0));

        $this->sender()->sendDue(20);
    }

    public function testGivesUpAfterTheSeventhFailedAttemptWithOneWarningThatHasNoToken(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1, 6), null);
        $this->curl->method('getStatus')->willReturn(401);
        $this->outbox->expects($this->once())->method('markFailed')->with(1, 'lease-1', 7, 'HTTP 401', $this->utc(0));
        $this->outbox->expects($this->never())->method('retryLater');
        $this->logger->expects($this->once())->method('warning')->with($this->anything(), $this->callback(function (array $context) {
            return $context['customer_id'] === 101 && strpos((string) json_encode($context), 'token-a') === false;
        }));

        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 1, 'throttled' => 0], $this->sender()->sendDue(20));
    }

    public function testARejectedBodyFailsAtOnce(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), null);
        $this->curl->method('getStatus')->willReturn(422);
        $this->outbox->expects($this->once())->method('markFailed')->with(1, 'lease-1', 1, 'HTTP 422', $this->utc(0));
        $this->outbox->expects($this->never())->method('retryLater');

        $this->sender()->sendDue(20);
    }

    public function testAStoreWithoutAUsableEndpointWaitsWithoutCalling(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), null);
        $this->curl->expects($this->never())->method('post');
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 1, 0, $this->utc(60), 'Webhook URL or secure token is not usable', $this->utc(0));

        $this->sender(null)->sendDue(20);
    }

    public function testAStoreWhoseConfigCannotBeReadWaitsWithItsAttemptCounted(): void
    {
        $this->endpoint->method('forStore')->willThrowException(new \RuntimeException('store not found'));
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), null);
        $this->curl->expects($this->never())->method('post');
        $this->outbox->expects($this->once())->method('retryLater')->with(1, 'lease-1', 1, 0, $this->utc(60), $this->anything(), $this->utc(0));

        $this->sender()->sendDue(20);
    }

    public function testDoesNothingWhileAnotherRunHoldsTheLock(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->outbox->expects($this->never())->method('claimNext');

        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 0, 'throttled' => 0], $this->sender()->sendDue(20));
    }

    public function testReleasesTheLockWhenTheRunThrows(): void
    {
        $this->outbox->method('claimNext')->willThrowException(new \RuntimeException('database gone'));
        $this->lockManager->expects($this->once())->method('unlock');

        $this->expectException(\RuntimeException::class);
        $this->sender()->sendDue(20);
    }

    public function testStopsAtTheLimitAndPurgesOldRows(): void
    {
        $this->outbox->method('claimNext')->willReturnOnConsecutiveCalls($this->row(1), $this->row(2), $this->row(3));
        $this->curl->method('getStatus')->willReturn(200);
        $this->outbox->expects($this->once())->method('purge')->with($this->utc(-7 * 86400), $this->utc(-30 * 86400));

        $this->assertSame(2, $this->sender()->sendDue(20, 2)['sent']);
    }
}
