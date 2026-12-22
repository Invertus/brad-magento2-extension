<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model\ShopperDeletions;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Where a store reports a deleted customer: its product sync webhook host and token.
 */
class Endpoint
{
    private const CONFIG_PATH_WEBHOOK_URL = 'bradsearch_search/sync/webhook_url';
    private const CONFIG_PATH_SECURE_TOKEN = 'bradsearch_search/sync/secure_token';

    private const WEBHOOK_SEGMENT = 'products-changed';
    private const DELETION_SEGMENT = 'shopper-deletions';

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var EncryptorInterface
     */
    private EncryptorInterface $encryptor;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param LoggerInterface $logger
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->logger = $logger;
    }

    /**
     * Answers null when the store has no webhook URL or token, or the URL cannot be turned into the deletion URL.
     *
     * @return array{url: string, token: string}|null
     */
    public function forStore(int $storeId): ?array
    {
        $webhookUrl = trim((string) $this->config(self::CONFIG_PATH_WEBHOOK_URL, $storeId));
        $encryptedToken = (string) $this->config(self::CONFIG_PATH_SECURE_TOKEN, $storeId);

        if ($webhookUrl === '' || $encryptedToken === '') {
            $this->logger->debug('BradSearch: Webhook URL or secure token is not set, customer deletion is not sent', [
                'store_id' => $storeId,
            ]);

            return null;
        }

        $token = trim((string) $this->encryptor->decrypt($encryptedToken));

        if ($token === '') {
            $this->logger->warning('BradSearch: Secure token cannot be decrypted, customer deletion is not sent', [
                'store_id' => $storeId,
            ]);

            return null;
        }

        $url = $this->deletionUrl($webhookUrl);

        if ($url === null) {
            $this->logger->warning('BradSearch: Webhook URL does not end with products-changed, customer deletion is not sent', [
                'store_id' => $storeId,
                'webhook_url' => $webhookUrl,
            ]);

            return null;
        }

        return ['url' => $url, 'token' => $token];
    }

    public function deletionUrl(string $webhookUrl): ?string
    {
        $pattern = '#/' . self::WEBHOOK_SEGMENT . '/?$#';

        if (preg_match($pattern, $webhookUrl) !== 1) {
            return null;
        }

        return (string) preg_replace($pattern, '/' . self::DELETION_SEGMENT, $webhookUrl);
    }

    /**
     * @return mixed
     */
    private function config(string $path, int $storeId)
    {
        return $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
