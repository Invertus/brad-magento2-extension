<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * What the nightly catalog check does with the differences it finds
 */
class CatalogCheckMode implements OptionSourceInterface
{
    public const OFF = 'off';
    public const REPORT = 'report';
    public const SEND = 'send';

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => self::OFF, 'label' => __('Off')],
            ['value' => self::REPORT, 'label' => __('Report only')],
            ['value' => self::SEND, 'label' => __('Send changed products')],
        ];
    }
}
