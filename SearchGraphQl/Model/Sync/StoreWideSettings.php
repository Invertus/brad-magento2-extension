<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use BradSearch\SearchGraphQl\Api\StoreWideSettingsProviderInterface;
use Magento\Framework\FlagManager;

/**
 * Notices when a setting that affects every product of a store view has changed since the catalog check
 * last handled it. A provider seen for the first time is only remembered: there is nothing to compare with.
 */
class StoreWideSettings
{
    private const FLAG_PREFIX = 'bradsearch_store_settings_';

    /**
     * @var FlagManager
     */
    private FlagManager $flagManager;

    /**
     * @var StoreWideSettingsProviderInterface[]
     */
    private array $providers;

    /**
     * @param FlagManager $flagManager
     * @param StoreWideSettingsProviderInterface[] $providers
     * @throws \InvalidArgumentException
     */
    public function __construct(FlagManager $flagManager, array $providers = [])
    {
        foreach ($providers as $name => $provider) {
            if (!$provider instanceof StoreWideSettingsProviderInterface) {
                throw new \InvalidArgumentException(sprintf(
                    'Settings provider "%s" must implement %s',
                    $name,
                    StoreWideSettingsProviderInterface::class
                ));
            }
        }

        $this->flagManager = $flagManager;
        $this->providers = $providers;
    }

    /**
     * @param int $storeId
     * @return array<string, string> provider name => hash of its settings now
     * @throws \JsonException
     */
    public function current(int $storeId): array
    {
        $current = [];
        foreach ($this->providers as $name => $provider) {
            $current[(string)$name] = (string)hash(
                'sha256',
                json_encode($provider->getSettings($storeId), JSON_THROW_ON_ERROR)
            );
        }

        return $current;
    }

    /**
     * @param int $storeId
     * @param array<string, string> $current From current()
     * @return string[] Names of the providers whose settings changed
     */
    public function changed(int $storeId, array $current): array
    {
        $known = $this->known($storeId);
        $changed = [];
        foreach ($current as $name => $hash) {
            if (isset($known[$name]) && $known[$name] !== $hash) {
                $changed[] = $name;
            }
        }

        return $changed;
    }

    /**
     * Remember providers not seen before, leave the changed ones for a check that sends them
     *
     * @param int $storeId
     * @param array<string, string> $current From current()
     * @return void
     */
    public function rememberNew(int $storeId, array $current): void
    {
        $known = $this->known($storeId);
        if (array_diff_key($current, $known) !== []) {
            $this->remember($storeId, $known + $current);
        }
    }

    /**
     * @param int $storeId
     * @param array<string, string> $current From current()
     * @return void
     */
    public function remember(int $storeId, array $current): void
    {
        $this->flagManager->saveFlag(self::FLAG_PREFIX . $storeId, $current);
    }

    /**
     * @param int $storeId
     * @return array<string, string>
     */
    private function known(int $storeId): array
    {
        $known = $this->flagManager->getFlagData(self::FLAG_PREFIX . $storeId);

        return is_array($known) ? $known : [];
    }
}
