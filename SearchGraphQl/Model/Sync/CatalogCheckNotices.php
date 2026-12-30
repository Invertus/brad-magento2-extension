<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\FlagManager;

/**
 * What the last catalog check needs someone to do, per store view. Shown in the admin by
 * Model\Notification\CatalogCheckMessage.
 */
class CatalogCheckNotices
{
    public const BASELINE = 'baseline';
    public const HELD = 'held';
    public const FAILED = 'failed';

    private const FLAG = 'bradsearch_catalog_check_notices';

    /**
     * @var FlagManager
     */
    private FlagManager $flagManager;

    /**
     * @param FlagManager $flagManager
     */
    public function __construct(FlagManager $flagManager)
    {
        $this->flagManager = $flagManager;
    }

    /**
     * @param array<string, int[]> $notices One of the constants above => store ids; replaces what was there
     * @return void
     */
    public function replace(array $notices): void
    {
        $notices = array_filter($notices);
        if ($notices !== $this->all()) {
            $this->flagManager->saveFlag(self::FLAG, $notices);
        }
    }

    /**
     * @param string $notice
     * @param int[]|null $storeIds Null for all
     * @return void
     */
    public function settle(string $notice, ?array $storeIds = null): void
    {
        $notices = $this->all();
        $notices[$notice] = $storeIds === null
            ? []
            : array_values(array_diff($notices[$notice] ?? [], $storeIds));
        $this->replace($notices);
    }

    /**
     * @return array<string, int[]>
     */
    public function all(): array
    {
        $notices = $this->flagManager->getFlagData(self::FLAG);

        return is_array($notices) ? $notices : [];
    }
}
