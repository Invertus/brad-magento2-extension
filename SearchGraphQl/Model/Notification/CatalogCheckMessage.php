<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Notification;

use BradSearch\SearchGraphQl\Model\Sync\CatalogCheckNotices;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\Phrase;

/**
 * Admin system message while the nightly catalog check waits for someone
 */
class CatalogCheckMessage implements MessageInterface
{
    /**
     * @var CatalogCheckNotices
     */
    private CatalogCheckNotices $notices;

    /**
     * @param CatalogCheckNotices $notices
     */
    public function __construct(CatalogCheckNotices $notices)
    {
        $this->notices = $notices;
    }

    /**
     * @inheritdoc
     */
    public function getIdentity()
    {
        return 'bradsearch_catalog_check_' . hash('sha256', (string)json_encode($this->notices->all()));
    }

    /**
     * @inheritdoc
     */
    public function isDisplayed()
    {
        return $this->notices->all() !== [];
    }

    /**
     * @inheritdoc
     */
    public function getText()
    {
        $texts = [];
        foreach ($this->notices->all() as $notice => $storeIds) {
            $texts[] = (string)$this->text($notice, implode(', ', $storeIds));
        }

        return implode(' ', $texts);
    }

    /**
     * @inheritdoc
     */
    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }

    /**
     * @param string $notice
     * @param string $storeIds
     * @return Phrase
     */
    private function text(string $notice, string $storeIds): Phrase
    {
        switch ($notice) {
            case CatalogCheckNotices::BASELINE:
                return __(
                    'BradSearch nightly catalog check sends nothing for store view %1: run '
                    . '"bin/magento bradsearch:catalog-check:baseline", then a full sync in BradSearch.',
                    $storeIds
                );
            case CatalogCheckNotices::HELD:
                return __(
                    'BradSearch nightly catalog check found unusually many deleted products, categories or options '
                    . 'in store view %1 and holds them back. If they really were deleted, run '
                    . '"bin/magento bradsearch:catalog-check:accept".',
                    $storeIds
                );
            default:
                return __(
                    'BradSearch nightly catalog check could not check all products of store view %1, see '
                    . 'var/log/bradsearch.log. It tries again the next night.',
                    $storeIds
                );
        }
    }
}
