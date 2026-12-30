<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

/**
 * Compares what BradSearch is reading with what the nightly check last handled, for everything the product hash does
 * not hold: category, option and attribute names, the products' other rows and store-wide settings.
 *
 * A rename or a setting that is undone before the next check leaves nothing to find, but the products read in between
 * keep it in BradSearch. Their own fingerprint is replaced then, so the next check sends them. Real-time sync does not
 * look at that fingerprint: a product it sends again and again in a day is not sent more often for it.
 */
class RelatedDataComparison
{
    /**
     * @var RelatedDataReader
     */
    private RelatedDataReader $reader;

    /**
     * @var RelatedFingerprints
     */
    private RelatedFingerprints $fingerprints;

    /**
     * @var StoreWideSettings
     */
    private StoreWideSettings $settings;

    /**
     * @param RelatedDataReader $reader
     * @param RelatedFingerprints $fingerprints
     * @param StoreWideSettings $settings
     */
    public function __construct(
        RelatedDataReader $reader,
        RelatedFingerprints $fingerprints,
        StoreWideSettings $settings
    ) {
        $this->reader = $reader;
        $this->fingerprints = $fingerprints;
        $this->settings = $settings;
    }

    /**
     * @param int $storeId
     * @return bool Whether a setting is not what the check last handled
     * @throws \JsonException
     */
    public function settingsDiffer(int $storeId): bool
    {
        return $this->settings->changed($storeId, $this->settings->current($storeId)) !== [];
    }

    /**
     * @param int $storeId
     * @param int[] $productIds What BradSearch reads
     * @param int[] $childIds Their children: a parent's price comes from a child's rows, not from its names
     * @param bool $all Every one of them was read in another state
     * @return void
     * @throws \JsonException
     */
    public function markIfOther(int $storeId, array $productIds, array $childIds, bool $all): void
    {
        $stored = $this->fingerprints->stored(
            $storeId,
            RelatedFingerprints::PRODUCT,
            array_values(array_unique(array_merge($productIds, $childIds)))
        );
        $other = $productIds;
        if (!$all) {
            $now = empty($stored) ? [] : $this->reader->productRows(array_keys($stored), [$storeId])[$storeId];
            $other = [array_keys(array_diff_assoc($now, $stored))];
            foreach (RelatedDataReader::NAMES as $type) {
                $other[] = $this->reader->productsUsing(
                    $type,
                    $this->otherNames($storeId, $type, $productIds),
                    $productIds,
                    $storeId
                );
            }
            $other = array_unique(array_merge(...$other));
        }

        $this->fingerprints->markRead($storeId, array_values(array_filter(
            $other,
            static function (int $productId) use ($stored): bool {
                return ($stored[$productId] ?? null) !== RelatedFingerprints::READ;
            }
        )));
    }

    /**
     * @param int $storeId
     * @param string $type
     * @param int[] $productIds
     * @return int[] Entries these products show that are not what the check last handled
     */
    private function otherNames(int $storeId, string $type, array $productIds): array
    {
        $ids = $this->reader->shownBy($type, $productIds, $storeId);
        if ($ids === []) {
            return [];
        }
        $now = $this->reader->names($type, $storeId, $ids);
        $stored = $this->fingerprints->stored($storeId, $type, $ids);

        $other = array_keys(array_diff_assoc($now, $stored));
        foreach (array_diff_key($stored, $now) as $id => $hash) {
            // Gone and held: the check knows, and sends its products once someone accepts it or it comes back.
            if (!isset(RelatedFingerprints::STATES[$hash])) {
                $other[] = $id;
            }
        }

        return $other;
    }
}
