<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Api;

use Magento\Catalog\Api\Data\ProductInterface;

/**
 * Optional companion of PriceCalculatorInterface, for calculators that read data of their own per product.
 *
 * A calculator that also implements this interface is given the whole page once, before any product on
 * it is priced, so it can load that data with one query instead of one per product.
 */
interface PricePreloaderInterface
{
    /**
     * Load what calculate() will need for these products.
     *
     * calculate() must still work for a product that was not preloaded.
     *
     * @param ProductInterface[] $products
     * @param int $storeId
     * @return void
     */
    public function preload(array $products, int $storeId): void;
}
