<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Data\Form\Element\Renderer\RendererInterface;

/**
 * Status of the saved API key, on top of the search configuration
 */
class ConnectionStatus extends Template implements RendererInterface
{
    /**
     * @var string
     */
    protected $_template = 'BradSearch_SearchGraphQl::connection/status.phtml';

    /**
     * @inheritdoc
     */
    public function render(AbstractElement $element)
    {
        return $this->toHtml();
    }

    /**
     * Address that checks the keys of the scope this page shows
     *
     * @return string
     */
    public function getCheckUrl(): string
    {
        return $this->getUrl('bradsearch/connection/check', [
            'website' => $this->getRequest()->getParam('website'),
            'store' => $this->getRequest()->getParam('store'),
        ]);
    }
}
