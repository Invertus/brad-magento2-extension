<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Observer;

use BradSearch\Analytics\Model\ShopperDeletions\CustomerOrders;
use BradSearch\Analytics\Model\ShopperDeletions\Endpoint;
use BradSearch\Analytics\Model\ShopperDeletions\Outbox;
use BradSearch\Analytics\Observer\CustomerDeleted;
use Magento\Customer\Model\Customer;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CustomerDeletedTest extends TestCase
{
    private const SHOP_A = ['url' => 'https://app.example.com/api/plugin/magento/shopper-deletions', 'token' => 'token-a'];
    private const SHOP_B = ['url' => 'https://app.example.com/api/plugin/magento/shopper-deletions', 'token' => 'token-b'];

    /** @var Outbox&MockObject */
    private $outbox;

    /** @var Endpoint&MockObject */
    private $endpoint;

    /** @var CustomerOrders&MockObject */
    private $customerOrders;

    /** @var LoggerInterface&MockObject */
    private $logger;

    protected function setUp(): void
    {
        $this->outbox = $this->createMock(Outbox::class);
        $this->endpoint = $this->createMock(Endpoint::class);
        $this->customerOrders = $this->createMock(CustomerOrders::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function observer(): CustomerDeleted
    {
        return new CustomerDeleted($this->endpoint, $this->outbox, $this->customerOrders, $this->logger);
    }

    /**
     * @param array<int, array{url: string, token: string}|null> $endpoints by store id
     * @param int|null $customerId
     */
    private function observe(array $endpoints, $customerId = 42): void
    {
        $this->endpoint->method('forStore')->willReturnCallback(function (int $storeId) use ($endpoints) {
            return $endpoints[$storeId];
        });

        $customer = $this->createMock(Customer::class);
        $customer->method('getId')->willReturn($customerId);
        $customer->method('getSharedStoreIds')->willReturn(array_map('strval', array_keys($endpoints)));

        $observer = new Observer(['event' => new DataObject(['customer' => $customer])]);

        $this->observer()->execute($observer);
    }

    public function testQueuesOneRowPerDistinctUrlAndToken(): void
    {
        $queued = [];
        $this->customerOrders->expects($this->once())->method('idsOf')->with(42)->willReturn([1001, 1002]);
        $this->outbox->method('add')->willReturnCallback(function (int $customerId, int $storeId, string $now, array $orderIds) use (&$queued) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $now);
            $queued[] = [$customerId, $storeId, $orderIds];

            return true;
        });

        $this->observe([1 => self::SHOP_A, 2 => self::SHOP_A, 3 => null, 4 => self::SHOP_B]);

        $this->assertSame([[42, 1, [1001, 1002]], [42, 4, [1001, 1002]]], $queued);
    }

    public function testACustomerWithoutOrdersIsQueuedWithNoOrderIds(): void
    {
        $this->customerOrders->method('idsOf')->willReturn([]);
        $this->outbox->expects($this->once())->method('add')->with(42, 1, $this->anything(), []);

        $this->observe([1 => self::SHOP_A]);
    }

    public function testAnOrderReadErrorNeverBreaksTheDelete(): void
    {
        $this->customerOrders->method('idsOf')->willThrowException(new \RuntimeException('sales_order locked'));
        $this->outbox->expects($this->never())->method('add');
        $this->logger->expects($this->once())->method('error');

        $this->observe([1 => self::SHOP_A]);
    }

    public function testNothingIsQueuedWithoutABradSearchStoreOrACustomerId(): void
    {
        $this->outbox->expects($this->never())->method('add');
        $this->customerOrders->expects($this->never())->method('idsOf');

        $this->observe([1 => null, 2 => null]);
        $this->observe([1 => self::SHOP_A], null);
    }

    public function testAQueueErrorNeverBreaksTheDelete(): void
    {
        $this->outbox->method('add')->willThrowException(new \RuntimeException('table missing'));
        $this->logger->expects($this->once())->method('error')->with($this->anything(), $this->callback(function (array $context) {
            return $context['customer_id'] === 42 && strpos((string) json_encode($context), 'token-a') === false;
        }));

        $this->observe([1 => self::SHOP_A]);
    }

    public function testAConfigErrorNeverBreaksTheDelete(): void
    {
        $this->endpoint->method('forStore')->willThrowException(new \RuntimeException('store not found'));
        $this->outbox->expects($this->never())->method('add');
        $this->logger->expects($this->once())->method('error');

        $this->observe([1 => self::SHOP_A]);
    }

    public function testAnEventWithoutACustomerIsIgnored(): void
    {
        $this->outbox->expects($this->never())->method('add');
        $this->logger->expects($this->never())->method('error');

        $this->observer()->execute(new Observer(['event' => new DataObject()]));
    }
}
