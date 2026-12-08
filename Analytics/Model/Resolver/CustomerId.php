<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model\Resolver;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class CustomerId implements ResolverInterface
{
    /**
     * @inheritdoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        $extensionAttributes = $context ? $context->getExtensionAttributes() : null;
        if (!$extensionAttributes || !$extensionAttributes->getIsCustomer()) {
            return null;
        }

        $customerId = (int) $context->getUserId();
        if ($customerId <= 0) {
            return null;
        }

        // Only the signed-in customer's own record gets an id.
        $customer = $value['model'] ?? null;
        if (!$customer instanceof CustomerInterface || (int) $customer->getId() !== $customerId) {
            return null;
        }

        return $customerId;
    }
}
