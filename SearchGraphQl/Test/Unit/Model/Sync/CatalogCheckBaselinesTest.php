<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model\Sync;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckBaselines;
use BradSearch\SearchGraphQl\Model\Sync\ChangeFilter;
use PHPUnit\Framework\TestCase;

class CatalogCheckBaselinesTest extends TestCase
{
    use InMemoryFlags;

    public function testDoneOnlyAfterACompleteOneOfTheSameHashes(): void
    {
        $this->assertFalse($this->baselines('v1')->isDone(1));
        $this->baselines('v1')->done(1);
        $this->assertTrue($this->baselines('v1')->isDone(1));
        $this->assertFalse($this->baselines('v1')->isDone(2));

        // A new attribute provider changes every hash.
        $this->assertFalse($this->baselines('v2')->isDone(1));

        $this->baselines('v1')->started(1);
        $this->assertFalse($this->baselines('v1')->isDone(1));
    }

    private function baselines(string $version): CatalogCheckBaselines
    {
        $filter = $this->createMock(ChangeFilter::class);
        $filter->method('hashVersion')->willReturn($version);

        return new CatalogCheckBaselines($this->flagManager(), $filter);
    }
}
