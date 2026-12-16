<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Store views the nightly catalog check works on: real-time sync on and the check in the asked mode
 */
class CatalogCheckStores
{
    private const CONFIG_PATH_MODE = 'bradsearch_search/sync/catalog_check';

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var WebhookNotifier
     */
    private WebhookNotifier $webhookNotifier;

    /**
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $scopeConfig
     * @param WebhookNotifier $webhookNotifier
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        WebhookNotifier $webhookNotifier
    ) {
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->webhookNotifier = $webhookNotifier;
    }

    /**
     * @return int[] Every store view with real-time sync on
     */
    public function syncEnabled(): array
    {
        $storeIds = [];
        foreach ($this->storeManager->getStores() as $store) {
            if ($this->webhookNotifier->isSyncEnabled((int)$store->getId())) {
                $storeIds[] = (int)$store->getId();
            }
        }

        return $storeIds;
    }

    /**
     * @param string $mode One of CatalogCheckMode
     * @return int[]
     */
    public function inMode(string $mode): array
    {
        return array_values(array_filter($this->syncEnabled(), function (int $storeId) use ($mode): bool {
            return $mode === (string)$this->scopeConfig->getValue(
                self::CONFIG_PATH_MODE,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }));
    }
}
