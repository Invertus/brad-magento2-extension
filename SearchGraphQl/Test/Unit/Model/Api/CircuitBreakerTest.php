<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Api;

use BradSearch\SearchGraphQl\Model\Api\CircuitBreaker;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CircuitBreakerTest extends TestCase
{
    private const URL = 'https://api.example.com/search';

    private CircuitBreaker $subject;
    private array $cache = [];
    private int $now = 1000;

    public function testOpensAfterThreeFailuresInARowForThirtySeconds(): void
    {
        $this->fail3Times(2);
        $this->assertTrue($this->subject->allows(self::URL));

        $this->subject->recordFailure(self::URL);
        $this->assertFalse($this->subject->allows(self::URL));

        $this->now += 29;
        $this->assertFalse($this->subject->allows(self::URL));
    }

    public function testASuccessStartsTheCountAgain(): void
    {
        $this->fail3Times(2);
        $this->subject->recordSuccess(self::URL);
        $this->fail3Times(2);

        $this->assertTrue($this->subject->allows(self::URL));
    }

    public function testLetsOneProbeThroughAfterThirtySeconds(): void
    {
        $this->fail3Times(3);
        $this->now += 30;

        $this->assertTrue($this->subject->allows(self::URL));
        $this->assertFalse($this->subject->allows(self::URL), 'other requests wait for the probe');
    }

    public function testAFailedProbeOpensAgainAtOnce(): void
    {
        $this->fail3Times(3);
        $this->now += 30;
        $this->subject->allows(self::URL);
        $this->now += 10;

        $this->subject->recordFailure(self::URL);
        $this->now += 29;

        $this->assertFalse($this->subject->allows(self::URL));
    }

    public function testASuccessfulProbeCloses(): void
    {
        $this->fail3Times(3);
        $this->now += 30;
        $this->subject->allows(self::URL);

        $this->subject->recordSuccess(self::URL);

        $this->assertTrue($this->subject->allows(self::URL));
        $this->assertTrue($this->subject->allows(self::URL));
    }

    public function testEachUrlIsCountedOnItsOwn(): void
    {
        $this->fail3Times(3);

        $this->assertTrue($this->subject->allows('https://api.example.com/facets'));
    }

    private function fail3Times(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->subject->recordFailure(self::URL);
        }
    }

    protected function setUp(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(function (string $id) {
            return $this->cache[$id] ?? false;
        });
        $cache->method('save')->willReturnCallback(function (string $data, string $id) {
            $this->cache[$id] = $data;

            return true;
        });
        $cache->method('remove')->willReturnCallback(function (string $id) {
            unset($this->cache[$id]);

            return true;
        });

        $this->subject = new CircuitBreaker(
            $cache,
            $this->createMock(LoggerInterface::class),
            function (): int {
                return $this->now;
            }
        );
    }
}
