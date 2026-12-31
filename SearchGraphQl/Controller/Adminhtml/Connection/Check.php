<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Controller\Adminhtml\Connection;

use BradSearch\SearchGraphQl\Model\Api\KeyCheck;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Block\Template;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Checks the saved API keys of a configuration scope, called by the status block after the page has loaded
 */
class Check extends Action implements HttpPostActionInterface
{
    /**
     * The same as the BradSearch configuration sections
     */
    public const ADMIN_RESOURCE = 'Magento_Config::config';

    /**
     * @var KeyCheck
     */
    private KeyCheck $keyCheck;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var LayoutInterface
     */
    private LayoutInterface $layout;

    /**
     * @param Context $context
     * @param KeyCheck $keyCheck
     * @param StoreManagerInterface $storeManager
     * @param LayoutInterface $layout
     */
    public function __construct(
        Context $context,
        KeyCheck $keyCheck,
        StoreManagerInterface $storeManager,
        LayoutInterface $layout
    ) {
        parent::__construct($context);
        $this->keyCheck = $keyCheck;
        $this->storeManager = $storeManager;
        $this->layout = $layout;
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $stores = $this->storesInScope();

        // A slow answer must not hold the session lock, other admin pages wait for it.
        $this->_session->writeClose();

        $block = $this->layout->createBlock(Template::class, '', ['data' => [
            'template' => 'BradSearch_SearchGraphQl::connection/result.phtml',
            'results' => $this->keyCheck->check($stores),
        ]]);

        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        return $result->setData(['html' => $block->toHtml()]);
    }

    /**
     * Store views that read their configuration from the scope of the page
     *
     * @return StoreInterface[]
     */
    private function storesInScope(): array
    {
        $store = $this->getRequest()->getParam('store');
        if ($store) {
            return [$this->storeManager->getStore($store)];
        }
        $website = $this->getRequest()->getParam('website');
        if (!$website) {
            return $this->storeManager->getStores();
        }
        $websiteId = (int)$this->storeManager->getWebsite($website)->getId();

        return array_filter($this->storeManager->getStores(), static function (StoreInterface $store) use ($websiteId) {
            return (int)$store->getWebsiteId() === $websiteId;
        });
    }
}
