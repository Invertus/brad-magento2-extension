<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit\Model;

use BradSearch\SearchGraphQl\Model\SidebarFilters;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use PHPUnit\Framework\TestCase;

class SidebarFiltersTest extends TestCase
{
    public function testKeepsWhatEachSideKnows(): void
    {
        $source = $this->createMock(AbstractSource::class);
        $source->method('getAllOptions')->willReturn([['value' => '41', 'label' => 'Bosch'], ['value' => '18', 'label' => '41']]);
        $attribute = $this->createMock(AbstractAttribute::class);
        $attribute->method('usesSource')->willReturn(true);
        $attribute->method('getSource')->willReturn($source);
        $eav = $this->createMock(EavConfig::class);
        $eav->method('getAttribute')->willReturn($attribute);
        $subject = new SidebarFilters($eav);
        $filters = ['brand' => ['in' => ['Bosch', '41', '18']]];

        $this->assertSame(['brand' => ['in' => ['41', '18']]], $subject->forShopSearch($filters));
        $this->assertSame(['brand' => ['in' => ['Bosch', '41']]], $subject->forBradSearch($filters), '41 is also a label');
    }

    public function testKeepsTheFilterWhenTheAttributeCannotBeRead(): void
    {
        $eav = $this->createMock(EavConfig::class);
        $eav->method('getAttribute')->willThrowException(new \RuntimeException('broken source'));
        $filters = ['brand' => ['eq' => 'Bosch']];

        $this->assertSame($filters, (new SidebarFilters($eav))->forShopSearch($filters));
    }
}
