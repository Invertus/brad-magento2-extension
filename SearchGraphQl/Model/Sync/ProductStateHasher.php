<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

/**
 * Turns what ProductStateReader read for one product into one hash per store view.
 *
 * Two hashes are equal only when everything BradSearch indexes for that store view is equal,
 * so a changelog entry whose hash did not move is a rewrite of the same data.
 */
class ProductStateHasher
{
    private const LIST_PARTS = ['categories', 'websites', 'stock', 'children', 'bundle', 'grouped'];

    /**
     * Hash one product's indexed data as one store view sees it.
     *
     * @param array<string, array<int, mixed>> $state Output of ProductStateReader::read()
     * @param int $productId
     * @param int $storeId
     * @param int $websiteId Website of the store view, for catalog rule prices
     * @param string $date Today in the store view's timezone (Y-m-d), for catalog rule prices
     * @param int[] $defaultScopeAttributeIds Attributes whose default value is hashed too, even under a store value
     * @param int $defaultViewId The website's default store view, whose own values of those attributes count too
     * @return string
     * @throws \JsonException
     */
    public function hash(
        array $state,
        int $productId,
        int $storeId,
        int $websiteId,
        string $date,
        array $defaultScopeAttributeIds = [],
        int $defaultViewId = 0
    ): string {
        $values = $state['attributes'][$productId] ?? [];
        $data = [
            'entity' => $state['entity'][$productId] ?? null,
            'attributes' => $this->effectiveAttributes($values, $storeId),
            'defaults' => $this->valuesAt(0, $values, $defaultScopeAttributeIds),
            'rule' => $state['rules'][$productId][$websiteId][$date] ?? null,
            'categoryIndex' => $this->sorted($state['categoryIndex'][$productId][$storeId] ?? []),
            'specialActive' => $state['specialActive'][$productId][$storeId] ?? null,
        ];

        $defaultView = $defaultViewId === 0
            ? []
            : $this->valuesAt($defaultViewId, $values, $defaultScopeAttributeIds);
        // Only when there are any, so every other product's hash stays what it was.
        if ($defaultView !== []) {
            $data['defaultView'] = $defaultView;
        }

        foreach (self::LIST_PARTS as $part) {
            $data[$part] = $this->sorted($state[$part][$productId] ?? []);
        }

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<int, string|int> $values
     * @return string[]
     */
    private function sorted(array $values): array
    {
        $values = array_map('strval', $values);
        sort($values, SORT_STRING);

        return $values;
    }

    /**
     * Pick each attribute's value the way Magento resolves it: a store row wins, even a NULL one.
     *
     * @param array<int, array<int, string|null>> $valuesByAttribute attribute id => store id => value hash
     * @param int $storeId
     * @return array<int, string|null>
     */
    private function effectiveAttributes(array $valuesByAttribute, int $storeId): array
    {
        $effective = [];
        foreach ($valuesByAttribute as $attributeId => $valuesByStore) {
            if (array_key_exists($storeId, $valuesByStore)) {
                $effective[$attributeId] = $valuesByStore[$storeId];
            } elseif (array_key_exists(0, $valuesByStore)) {
                $effective[$attributeId] = $valuesByStore[0];
            }
        }
        ksort($effective);

        return $effective;
    }

    /**
     * One store view's own values (0: the default scope's) of attributes a price calculator reads from there.
     *
     * @param int $storeId
     * @param array<int, array<int, string|null>> $valuesByAttribute attribute id => store id => value hash
     * @param int[] $attributeIds
     * @return array<int, string|null>
     */
    private function valuesAt(int $storeId, array $valuesByAttribute, array $attributeIds): array
    {
        $found = [];
        foreach ($attributeIds as $attributeId) {
            if (array_key_exists($storeId, $valuesByAttribute[$attributeId] ?? [])) {
                $found[$attributeId] = $valuesByAttribute[$attributeId][$storeId];
            }
        }
        ksort($found);

        return $found;
    }
}
