<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Api;

use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Stops calling an API URL that keeps failing, so shoppers do not wait for it during an outage.
 * Each API key is counted on its own: store views and shops share the URL, and one store's errors
 * or rate limit must not switch the others off.
 *
 * After FAILURES_TO_OPEN failures in a row, requests are skipped for OPEN_SECONDS. Then one request
 * tries again: a success ends the skipping, a failure starts it anew. The state lives in Magento's
 * cache, shared by all PHP processes. Two requests arriving together may both probe or lose a count;
 * that costs one extra wait, so no lock is taken.
 */
class CircuitBreaker
{
    private const FAILURES_TO_OPEN = 3;
    private const OPEN_SECONDS = 30;
    /** A count or an open state older than this is forgotten */
    private const STATE_TTL = 600;

    private const FAILURES_KEY = 'bradsearch_api_failures_';
    private const OPEN_KEY = 'bradsearch_api_open_';

    private CacheInterface $cache;

    private LoggerInterface $logger;

    /**
     * @var callable
     */
    private $now;

    /**
     * @param CacheInterface $cache
     * @param LoggerInterface $logger
     * @param callable|null $now
     */
    public function __construct(CacheInterface $cache, LoggerInterface $logger, ?callable $now = null)
    {
        $this->cache = $cache;
        $this->logger = $logger;
        $this->now = $now ?? 'time';
    }

    /**
     * Whether to call the URL now
     *
     * @param string $url
     * @param string $token the store's API key
     * @return bool
     */
    public function allows(string $url, string $token = ''): bool
    {
        $openUntil = (int)$this->cache->load(self::OPEN_KEY . $this->id($url, $token));
        if ($openUntil === 0) {
            return true;
        }
        if (($this->now)() < $openUntil) {
            return false;
        }

        // This request is the probe; the others keep skipping until it has answered.
        $this->open($url, $token);

        return true;
    }

    /**
     * @param string $url
     * @param string $token
     * @return void
     */
    public function recordSuccess(string $url, string $token = ''): void
    {
        $id = $this->id($url, $token);
        foreach ([self::FAILURES_KEY . $id, self::OPEN_KEY . $id] as $key) {
            if ($this->cache->load($key)) {
                $this->cache->remove($key);
            }
        }
    }

    /**
     * @param string $url
     * @param string $token
     * @return void
     */
    public function recordFailure(string $url, string $token = ''): void
    {
        $key = self::FAILURES_KEY . $this->id($url, $token);
        $failures = (int)$this->cache->load($key) + 1;
        $this->cache->save((string)$failures, $key, [], self::STATE_TTL);

        if ($failures >= self::FAILURES_TO_OPEN) {
            $this->open($url, $token);
            $this->logger->warning('BradSearch API keeps failing, using the shop search for a while', [
                'url' => $url,
                'failures' => $failures,
                'seconds' => self::OPEN_SECONDS,
            ]);
        }
    }

    /**
     * @param string $url
     * @param string $token
     * @return void
     */
    private function open(string $url, string $token): void
    {
        $this->cache->save(
            (string)(($this->now)() + self::OPEN_SECONDS),
            self::OPEN_KEY . $this->id($url, $token),
            [],
            self::STATE_TTL
        );
    }

    /**
     * @param string $url
     * @param string $token
     * @return string
     */
    private function id(string $url, string $token): string
    {
        return md5($url . "\n" . $token);
    }
}
