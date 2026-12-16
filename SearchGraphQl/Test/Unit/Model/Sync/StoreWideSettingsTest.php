<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Api\StoreWideSettingsProviderInterface;
use BradSearch\SearchGraphQl\Model\Sync\StoreWideSettings;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;

class StoreWideSettingsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $flags = [];

    public function testAProviderSeenForTheFirstTimeIsRememberedNotChanged(): void
    {
        $settings = $this->settings(['tax' => ['rate' => 21]]);

        $this->assertSame([], $settings->changed(1, $settings->current(1)));
        $settings->rememberNew(1, $settings->current(1));

        // A provider added later does not count as a change either, and the known one is kept.
        $two = $this->settings(['tax' => ['rate' => 22], 'markup' => ['x' => 1]]);
        $two->rememberNew(1, $two->current(1));
        $this->assertSame(['tax'], $two->changed(1, $two->current(1)));
    }

    public function testAChangeStaysUntilItIsRemembered(): void
    {
        $before = $this->settings(['tax' => ['rate' => 21]]);
        $before->remember(1, $before->current(1));
        $after = $this->settings(['tax' => ['rate' => 22]]);

        $after->rememberNew(1, $after->current(1));
        $this->assertSame(['tax'], $after->changed(1, $after->current(1)));
        $after->remember(1, $after->current(1));
        $this->assertSame([], $after->changed(1, $after->current(1)));
    }

    public function testRefusesAProviderOfAnotherType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StoreWideSettings($this->createMock(FlagManager::class), ['bad' => new \stdClass()]);
    }

    /**
     * @param array<string, array<string, mixed>> $values provider name => its settings
     */
    private function settings(array $values): StoreWideSettings
    {
        $manager = $this->createMock(FlagManager::class);
        $manager->method('getFlagData')->willReturnCallback(function (string $code) {
            return $this->flags[$code] ?? null;
        });
        $manager->method('saveFlag')->willReturnCallback(function (string $code, $value): bool {
            $this->flags[$code] = $value;
            return true;
        });

        return new StoreWideSettings($manager, array_map(function (array $settings) {
            $provider = $this->createMock(StoreWideSettingsProviderInterface::class);
            $provider->method('getSettings')->willReturn($settings);
            return $provider;
        }, $values));
    }
}
