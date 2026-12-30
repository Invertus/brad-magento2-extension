<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Model\Resolver;

use BradSearch\Analytics\Model\Resolver\CustomerId;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use PHPUnit\Framework\TestCase;

class CustomerIdTest extends TestCase
{
    /** @var CustomerId */
    private $resolver;

    protected function setUp(): void
    {
        $this->resolver = new CustomerId();
    }

    public function testReturnsTheSignedInCustomersId(): void
    {
        $this->assertSame(42, $this->resolve($this->context(true, 42), ['model' => $this->customer(42)]));
    }

    public function testReturnsTheIdAsAnIntegerWhenTheContextGivesAString(): void
    {
        $this->assertSame(42, $this->resolve($this->context(true, '42'), ['model' => $this->customer('42')]));
    }

    public function testReturnsNullWhenTheParentHasNoModel(): void
    {
        $this->assertNull($this->resolve($this->context(true, 42), []));
        $this->assertNull($this->resolve($this->context(true, 42), null));
    }

    public function testReturnsNullWhenTheModelIsNotACustomer(): void
    {
        $notACustomer = new class {
            public function getId()
            {
                return 42;
            }
        };

        $this->assertNull($this->resolve($this->context(true, 42), ['model' => $notACustomer]));
    }

    public function testReturnsNullForAGuest(): void
    {
        $this->assertNull($this->resolve($this->context(false, null), ['model' => $this->customer(42)]));
        $this->assertNull($this->resolve($this->context(false, 0), ['model' => $this->customer(42)]));
        $this->assertNull($this->resolve($this->context(null, null), ['model' => $this->customer(42)]));
    }

    public function testReturnsNullForANonCustomerUserWithAnId(): void
    {
        $this->assertNull($this->resolve($this->context(false, 7), ['model' => $this->customer(7)]));
    }

    public function testReturnsNullWhenTheCustomerFlagIsSetButThereIsNoUserId(): void
    {
        $this->assertNull($this->resolve($this->context(true, 0), ['model' => $this->customer(42)]));
        $this->assertNull($this->resolve($this->context(true, null), ['model' => $this->customer(42)]));
    }

    public function testReturnsNullWhenTheRecordBelongsToAnotherCustomer(): void
    {
        $this->assertNull($this->resolve($this->context(true, 42), ['model' => $this->customer(43)]));
    }

    public function testNeverReadsTheIdFromTheParentValue(): void
    {
        $this->assertNull($this->resolve($this->context(false, null), ['id' => 43, 'model' => $this->customer(43)]));
        $this->assertNull($this->resolve($this->context(true, 42), ['id' => 42]));
        $this->assertSame(42, $this->resolve($this->context(true, 42), ['id' => 43, 'model' => $this->customer(42)]));
    }

    public function testReturnsNullWithoutExtensionAttributes(): void
    {
        $context = new class {
            public function getExtensionAttributes()
            {
                return null;
            }

            public function getUserId()
            {
                return 42;
            }
        };

        $this->assertNull($this->resolve($context, ['model' => $this->customer(42)]));
        $this->assertNull($this->resolve(null, ['model' => $this->customer(42)]));
    }

    /**
     * @param mixed $context
     * @return mixed
     */
    private function resolve($context, ?array $value)
    {
        return $this->resolver->resolve(
            $this->createMock(Field::class),
            $context,
            $this->createMock(ResolveInfo::class),
            $value
        );
    }

    /**
     * @param bool|null $isCustomer
     * @param int|string|null $userId
     */
    private function context($isCustomer, $userId): object
    {
        $extensionAttributes = new class($isCustomer) {
            private $isCustomer;
            public function __construct($isCustomer) { $this->isCustomer = $isCustomer; }
            public function getIsCustomer() { return $this->isCustomer; }
        };

        return new class($extensionAttributes, $userId) {
            private $ext;
            private $userId;
            public function __construct($ext, $userId) { $this->ext = $ext; $this->userId = $userId; }
            public function getExtensionAttributes() { return $this->ext; }
            public function getUserId() { return $this->userId; }
        };
    }

    /**
     * @param int|string $id
     */
    private function customer($id): CustomerInterface
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn($id);

        return $customer;
    }
}
