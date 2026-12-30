<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model\ShopperDeletions;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Deleted customers waiting to be reported. Times are UTC strings (Y-m-d H:i:s).
 */
class Outbox
{
    public const TABLE = 'bradsearch_shopper_deletion_outbox';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    private const ERROR_LENGTH = 255;

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * Queues a customer once per store; answers false when it was queued before.
     *
     * @param int[] $orderIds
     */
    public function add(int $customerId, int $storeId, string $now, array $orderIds = []): bool
    {
        return $this->connection()->insertArray(
            $this->table(),
            ['customer_id', 'store_id', 'order_ids', 'status', 'attempts', 'next_attempt_at', 'created_at', 'updated_at'],
            [[$customerId, $storeId, (string) json_encode(array_values($orderIds)), self::STATUS_PENDING, 0, $now, $now, $now]],
            AdapterInterface::INSERT_IGNORE
        ) === 1;
    }

    /**
     * Leases the oldest due row until $leaseUntil, so a parallel run skips it.
     *
     * @return array{entity_id: int, customer_id: int, store_id: int, order_ids: int[], attempts: int, chunks_sent: int, lease: string}|null
     */
    public function claimNext(string $now, string $leaseUntil): ?array
    {
        $connection = $this->connection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->table(), ['entity_id', 'customer_id', 'store_id', 'order_ids', 'attempts', 'chunks_sent'])
                ->where('status = ?', self::STATUS_PENDING)
                ->where('next_attempt_at <= ?', $now)
                ->order(['next_attempt_at ASC', 'entity_id ASC'])
                ->limit(1)
        );

        if (!$row) {
            return null;
        }

        $leased = $connection->update(
            $this->table(),
            ['next_attempt_at' => $leaseUntil],
            [
                'entity_id = ?' => (int) $row['entity_id'],
                'status = ?' => self::STATUS_PENDING,
                'next_attempt_at <= ?' => $now,
            ]
        );

        if ($leased !== 1) {
            return null;
        }

        return [
            'entity_id' => (int) $row['entity_id'],
            'customer_id' => (int) $row['customer_id'],
            'store_id' => (int) $row['store_id'],
            'order_ids' => $this->orderIds($row['order_ids'] ?? null),
            'attempts' => (int) $row['attempts'],
            'chunks_sent' => (int) ($row['chunks_sent'] ?? 0),
            'lease' => $leaseUntil,
        ];
    }

    // Result writes apply only while the row still holds $lease.
    public function markSent(int $id, string $lease, int $attempts, string $now): void
    {
        $this->finish($id, $lease, [
            'status' => self::STATUS_SENT,
            'attempts' => $attempts,
            'last_error' => null,
            'updated_at' => $now,
        ]);
    }

    public function retryLater(int $id, string $lease, int $attempts, int $chunksSent, string $nextAttemptAt, string $error, string $now): void
    {
        $this->finish($id, $lease, [
            'attempts' => $attempts,
            'chunks_sent' => $chunksSent,
            'next_attempt_at' => $nextAttemptAt,
            'last_error' => substr($error, 0, self::ERROR_LENGTH),
            'updated_at' => $now,
        ]);
    }

    public function markFailed(int $id, string $lease, int $attempts, string $error, string $now): void
    {
        $this->finish($id, $lease, [
            'status' => self::STATUS_FAILED,
            'attempts' => $attempts,
            'last_error' => substr($error, 0, self::ERROR_LENGTH),
            'updated_at' => $now,
        ]);
    }

    public function purge(string $sentBefore, string $failedBefore): void
    {
        $connection = $this->connection();
        $connection->delete($this->table(), [
            '(status = ' . $connection->quote(self::STATUS_SENT) . ' AND updated_at < ' . $connection->quote($sentBefore) . ')'
            . ' OR (status = ' . $connection->quote(self::STATUS_FAILED) . ' AND updated_at < ' . $connection->quote($failedBefore) . ')',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function finish(int $id, string $lease, array $values): void
    {
        $this->connection()->update($this->table(), $values, [
            'entity_id = ?' => $id,
            'status = ?' => self::STATUS_PENDING,
            'next_attempt_at = ?' => $lease,
        ]);
    }

    /**
     * @param mixed $json
     * @return int[]
     */
    private function orderIds($json): array
    {
        $ids = is_string($json) ? json_decode($json, true) : null;

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
