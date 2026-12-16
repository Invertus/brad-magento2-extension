<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use Magento\Framework\FlagManager;

trait InMemoryFlags
{
    /** @var array<string, mixed> */
    private array $flags = [];

    private function flagManager(): FlagManager
    {
        $manager = $this->createMock(FlagManager::class);
        $manager->method('getFlagData')->willReturnCallback(function (string $code) {
            return $this->flags[$code] ?? null;
        });
        $manager->method('saveFlag')->willReturnCallback(function (string $code, $value): bool {
            // Flags are stored as JSON: what does not survive that must not pass a test.
            $this->flags[$code] = json_decode((string)json_encode($value), true);
            return true;
        });
        $manager->method('deleteFlag')->willReturnCallback(function (string $code): bool {
            unset($this->flags[$code]);
            return true;
        });

        return $manager;
    }
}
