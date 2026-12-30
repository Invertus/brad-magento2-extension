<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Notification\CatalogCheckMessage;
use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use PHPUnit\Framework\TestCase;

class CatalogCheckNoticesTest extends TestCase
{
    use InMemoryFlags;

    public function testTheAdminSeesWhatWaitsForSomeoneUntilItIsSettled(): void
    {
        $notices = new CatalogCheckNotices($this->flagManager());
        $message = new CatalogCheckMessage($notices);
        $this->assertFalse($message->isDisplayed());

        $notices->replace([CatalogCheckNotices::BASELINE => [1, 2], CatalogCheckNotices::HELD => [3], 'failed' => []]);
        $this->assertTrue($message->isDisplayed());
        $this->assertStringContainsString('store view 1, 2: run "bin/magento bradsearch:catalog-check:baseline"', $message->getText());
        $this->assertStringContainsString('store view 3 and holds them back', $message->getText());
        $this->assertStringContainsString('bradsearch:catalog-check:accept', $message->getText());
        $before = $message->getIdentity();

        $notices->settle(CatalogCheckNotices::BASELINE, [1]);
        $this->assertStringContainsString('store view 2: run', $message->getText());
        $this->assertNotSame($before, $message->getIdentity());

        $notices->settle(CatalogCheckNotices::BASELINE, [2]);
        $notices->settle(CatalogCheckNotices::HELD);
        $this->assertFalse($message->isDisplayed());
    }
}
