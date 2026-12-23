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
use Psr\Log\NullLogger;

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

    /**
     * What it last answered is kept, so a change made while it failed is still found afterwards.
     */
    public function testAProviderThatFailsIsNoChangeAndLosesNone(): void
    {
        $before = $this->settings(['tax' => ['rate' => 21], 'prices' => ['x' => 1]]);
        $before->remember(1, $before->current(1));

        $failing = $this->settings(['tax' => ['rate' => 22], 'prices' => new \RuntimeException('no table')]);
        $current = $failing->current(1);
        $this->assertNull($current['prices']);
        $this->assertSame(['tax'], $failing->changed(1, $current));
        $failing->rememberNew(1, $current);
        $failing->remember(1, $current);

        $after = $this->settings(['tax' => ['rate' => 22], 'prices' => ['x' => 2]]);
        $this->assertSame(['prices'], $after->changed(1, $after->current(1)));
    }

    public function testRefusesAProviderOfAnotherType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StoreWideSettings($this->createMock(FlagManager::class), new NullLogger(), ['bad' => new \stdClass()]);
    }

    /**
     * @param array<string, array<string, mixed>|\Throwable> $values provider name => its settings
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

        return new StoreWideSettings($manager, new NullLogger(), array_map(function ($settings) {
            $provider = $this->createMock(StoreWideSettingsProviderInterface::class);
            if ($settings instanceof \Throwable) {
                $provider->method('getSettings')->willThrowException($settings);
            } else {
                $provider->method('getSettings')->willReturn($settings);
            }
            return $provider;
        }, $values));
    }
}
