<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model\ShopperDeletions;

use BradSearch\Analytics\Model\OrderEvents\RetryPolicy;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

class OutboxSender
{
    public const BATCH_SIZE = 20;
    // BradSearch takes at most this many order ids per request.
    public const ORDER_IDS_PER_REQUEST = 100;

    private const LOCK_NAME = 'bradsearch_shopper_deletion_outbox';
    private const TIMEOUT_SECONDS = 10;
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const STATUS_TOO_MANY_REQUESTS = 429;
    // A throttled row waits this long and keeps its attempt count.
    private const THROTTLE_WAIT_SECONDS = 60;
    /** A run that dies leaves its row leased this long, then the row is due again. */
    private const LEASE_SECONDS = 120;
    private const SENT_KEEP_DAYS = 7;
    private const FAILED_KEEP_DAYS = 30;
    // A store without a usable URL or token waits like any other endpoint problem.
    private const STATUS_NOT_CONFIGURED = -1;

    /**
     * @var Outbox
     */
    private Outbox $outbox;

    /**
     * @var Endpoint
     */
    private Endpoint $endpoint;

    /**
     * @var CurlFactory
     */
    private CurlFactory $curlFactory;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var RetryPolicy
     */
    private RetryPolicy $retryPolicy;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var callable
     */
    private $now;

    /**
     * @param Outbox $outbox
     * @param Endpoint $endpoint
     * @param CurlFactory $curlFactory
     * @param LockManagerInterface $lockManager
     * @param RetryPolicy $retryPolicy
     * @param LoggerInterface $logger
     * @param callable|null $now
     */
    public function __construct(
        Outbox $outbox,
        Endpoint $endpoint,
        CurlFactory $curlFactory,
        LockManagerInterface $lockManager,
        RetryPolicy $retryPolicy,
        LoggerInterface $logger,
        ?callable $now = null
    ) {
        $this->outbox = $outbox;
        $this->endpoint = $endpoint;
        $this->curlFactory = $curlFactory;
        $this->lockManager = $lockManager;
        $this->retryPolicy = $retryPolicy;
        $this->logger = $logger;
        $this->now = $now ?? 'time';
    }

    /**
     * Sends due deletions oldest first; one run at a time.
     *
     * @return array{sent: int, retry: int, failed: int, throttled: int}
     */
    public function sendDue(int $budgetSeconds, int $limit = self::BATCH_SIZE): array
    {
        $result = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'throttled' => 0];

        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            return $result;
        }

        try {
            $deadline = $this->clock() + $budgetSeconds;

            for ($i = 0; $i < $limit && $this->clock() < $deadline; $i++) {
                $now = $this->clock();
                $row = $this->outbox->claimNext($this->format($now), $this->format($now + self::LEASE_SECONDS));

                if ($row === null) {
                    break;
                }

                $outcome = $this->sendRow($row);
                $result[$outcome]++;

                if ($outcome === 'throttled') {
                    break;
                }
            }

            $now = $this->clock();
            $this->outbox->purge(
                $this->format($now - self::SENT_KEEP_DAYS * 86400),
                $this->format($now - self::FAILED_KEEP_DAYS * 86400)
            );
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }

        return $result;
    }

    /**
     * @param array{entity_id: int, customer_id: int, store_id: int, order_ids: int[], attempts: int, chunks_sent: int, lease: string} $row
     */
    private function sendRow(array $row): string
    {
        $attempts = $row['attempts'] + 1;
        [$status, $error, $chunksSent] = $this->postAll($row['store_id'], $row['customer_id'], $row['order_ids'], $row['chunks_sent']);
        $now = $this->clock();

        if ($this->retryPolicy->isSent($status)) {
            $this->outbox->markSent($row['entity_id'], $row['lease'], $attempts, $this->format($now));

            return 'sent';
        }

        if ($status === self::STATUS_TOO_MANY_REQUESTS) {
            $this->outbox->retryLater($row['entity_id'], $row['lease'], $row['attempts'], $chunksSent, $this->format($now + self::THROTTLE_WAIT_SECONDS), $error, $this->format($now));

            return 'throttled';
        }

        $context = ['customer_id' => $row['customer_id'], 'store_id' => $row['store_id'], 'attempts' => $attempts, 'error' => $error];
        $delay = $this->retryPolicy->isRetryable($status) ? $this->retryPolicy->delayAfter($attempts) : null;

        if ($delay !== null) {
            $this->outbox->retryLater($row['entity_id'], $row['lease'], $attempts, $chunksSent, $this->format($now + $delay), $error, $this->format($now));
            $this->logger->debug('BradSearch: Customer deletion not sent, will retry', $context + ['retry_in_seconds' => $delay]);

            return 'retry';
        }

        $this->outbox->markFailed($row['entity_id'], $row['lease'], $attempts, $error, $this->format($now));
        $this->logger->warning('BradSearch: Customer deletion could not be sent and is given up', $context);

        return 'failed';
    }

    /**
     * One request per chunk of order ids, from the first chunk not yet accepted; a deletion can be repeated.
     *
     * @param int[] $orderIds
     * @return array{0: int, 1: string, 2: int} the last status, its error text and the chunks accepted so far
     */
    private function postAll(int $storeId, int $customerId, array $orderIds, int $chunksSent): array
    {
        try {
            $target = $this->endpoint->forStore($storeId);
        } catch (\Throwable $e) {
            // A store deleted after the customer was queued has no config any more.
            $target = null;
        }

        if ($target === null) {
            return [self::STATUS_NOT_CONFIGURED, 'Webhook URL or secure token is not usable', $chunksSent];
        }

        $chunks = array_chunk($orderIds, self::ORDER_IDS_PER_REQUEST) ?: [[]];
        $result = [0, ''];

        for ($i = min($chunksSent, count($chunks) - 1); $i < count($chunks); $i++) {
            $result = $this->post($target, $customerId, $chunks[$i]);

            if (!$this->retryPolicy->isSent($result[0])) {
                return [$result[0], $result[1], $i];
            }
        }

        return [$result[0], $result[1], count($chunks)];
    }

    /**
     * @param array{url: string, token: string} $target
     * @param int[] $orderIds
     * @return array{0: int, 1: string} the HTTP status (0 on a timeout or network error) and an error text
     */
    private function post(array $target, int $customerId, array $orderIds): array
    {
        $curl = $this->curlFactory->create();
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('Accept', 'application/json');
        $curl->addHeader('Authorization', 'Bearer ' . $target['token']);
        $curl->setOption(CURLOPT_TIMEOUT, self::TIMEOUT_SECONDS);
        $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);

        try {
            $body = ['customer_id' => (string) $customerId] + ($orderIds === [] ? [] : ['order_ids' => $orderIds]);
            $curl->post($target['url'], (string) json_encode($body));
        } catch (\Throwable $e) {
            return [0, get_class($e) . ': ' . $e->getMessage()];
        }

        $status = (int) $curl->getStatus();

        return [$status, $this->retryPolicy->isSent($status) ? '' : 'HTTP ' . $status];
    }

    private function clock(): int
    {
        return (int) call_user_func($this->now);
    }

    private function format(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
