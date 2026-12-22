<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model;

use Magento\Eav\Model\Config as EavConfig;

/**
 * Drops sidebar filter values the search about to run does not know.
 *
 * For a dropdown attribute BradSearch's filter values are option labels and the shop's are option ids.
 * A shopper who picked a filter while one side answered and searches again while the other does
 * would get an empty page. Other attributes mean the same on both sides and are left alone.
 */
class SidebarFilters
{
    private EavConfig $eavConfig;

    /**
     * @param EavConfig $eavConfig
     */
    public function __construct(EavConfig $eavConfig)
    {
        $this->eavConfig = $eavConfig;
    }

    /**
     * @param array $filters GraphQL filter argument
     * @return array Without values that are not option ids
     */
    public function forShopSearch(array $filters): array
    {
        return $this->keep($filters, static function (string $value, array $ids, array $labels): bool {
            return isset($ids[$value]);
        });
    }

    /**
     * @param array $filters GraphQL filter argument
     * @return array Without values that are option ids and not labels
     */
    public function forBradSearch(array $filters): array
    {
        return $this->keep($filters, static function (string $value, array $ids, array $labels): bool {
            return isset($labels[$value]) || !isset($ids[$value]);
        });
    }

    /**
     * @param array $filters
     * @param callable $known fn(string $value, array $ids, array $labels): bool
     * @return array
     */
    private function keep(array $filters, callable $known): array
    {
        foreach ($filters as $code => $condition) {
            if (!isset($condition['eq']) && !isset($condition['in'])) {
                continue;
            }

            $options = $this->options((string)$code);
            if ($options === null) {
                continue;
            }
            [$ids, $labels] = $options;

            foreach (['eq', 'in'] as $operator) {
                if (!isset($condition[$operator])) {
                    continue;
                }
                $values = array_values(array_filter(
                    (array)$condition[$operator],
                    static function ($value) use ($known, $ids, $labels): bool {
                        return $known((string)$value, $ids, $labels);
                    }
                ));
                if ($values === []) {
                    unset($condition[$operator]);
                } else {
                    $condition[$operator] = $operator === 'eq' ? $values[0] : $values;
                }
            }

            if ($condition === []) {
                unset($filters[$code]);
            } else {
                $filters[$code] = $condition;
            }
        }

        return $filters;
    }

    /**
     * @param string $code
     * @return array{0: array<string, true>, 1: array<string, true>}|null Ids and labels of a dropdown
     *         attribute's options; null for any other attribute, or one that cannot be read
     */
    private function options(string $code): ?array
    {
        try {
            $attribute = $this->eavConfig->getAttribute('catalog_product', $code);
            if (!$attribute->usesSource()) {
                return null;
            }

            $ids = [];
            $labels = [];
            foreach ($attribute->getSource()->getAllOptions() as $option) {
                if (!is_array($option['value'] ?? null)) {
                    $ids[(string)($option['value'] ?? '')] = true;
                    $labels[(string)($option['label'] ?? '')] = true;
                }
            }

            return [$ids, $labels];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
