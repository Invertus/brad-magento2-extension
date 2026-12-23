<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Api;

/**
 * Names settings that change what BradSearch indexes for every product of a store view.
 *
 * The product hash holds product data only, so a change to a tax rate or to a price coefficient moves
 * prices without moving any hash. The nightly catalog check compares these values with the ones it saw
 * last and sends the whole store view when they differ. A module whose PriceCalculatorInterface reads
 * such settings registers a provider in di.xml, on the providers argument of
 * BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings.
 */
interface StoreWideSettingsProviderInterface
{
    /**
     * @param int $storeId
     * @return array<int|string, mixed> Anything json_encode() takes, in a stable order
     */
    public function getSettings(int $storeId): array;
}
