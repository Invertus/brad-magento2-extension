<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Sync;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Webhook Notifier Service
 *
 * Sends HTTP POST notifications to Laravel backend when products change.
 */
class WebhookNotifier
{
    private const CONFIG_PATH_WEBHOOK_URL = 'bradsearch_search/sync/webhook_url';
    private const CONFIG_PATH_SECURE_TOKEN = 'bradsearch_search/sync/secure_token';
    private const CONFIG_PATH_SYNC_ENABLED = 'bradsearch_search/sync/enabled';

    /**
     * Tells BradSearch the ids passed the change filter, so the same ids a minute later are a new
     * change and must not be dropped as a duplicate push.
     */
    private const HEADER_CHANGES_ONLY = 'X-BradSearch-Changes-Only';

    /**
     * BradSearch counts a store's pushes per minute: without a Retry-After, the next window is at most this far away
     */
    private const RATE_LIMIT_WAIT = 60;

    private const TIMEOUT = 30;
    private const CONNECT_TIMEOUT = 10;

    /**
     * @var Curl
     */
    private Curl $curl;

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
     * @var bool
     */
    private bool $refused = false;

    /**
     * @var int|null
     */
    private ?int $rateLimitWait = null;

    /**
     * @param Curl $curl
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param LoggerInterface $logger
     */
    public function __construct(
        Curl $curl,
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        LoggerInterface $logger
    ) {
        $this->curl = $curl;
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->logger = $logger;
    }

    /**
     * Check if sync is enabled for the given store
     *
     * @param int $storeId
     * @return bool
     */
    public function isSyncEnabled(int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::CONFIG_PATH_SYNC_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Equal for store views that push to the same store in BradSearch
     *
     * @param int $storeId
     * @return string
     */
    public function destination(int $storeId): string
    {
        return (string)hash('sha256', $this->getWebhookUrl($storeId) . "\n" . $this->getSecureToken($storeId));
    }

    /**
     * Whether BradSearch certainly did not take the last push: no request reached it, or it answered 4xx. After
     * a timeout or a 5xx it may be reading the products all the same.
     *
     * @return bool
     */
    public function wasRefused(): bool
    {
        return $this->refused;
    }

    /**
     * Whether BradSearch refused the last push because the store was told of changes too often, and for how long
     *
     * @return int|null Seconds to wait, as its Retry-After says; null when it did not refuse for that
     */
    public function rateLimitWait(): ?int
    {
        return $this->rateLimitWait;
    }

    /**
     * Send webhook notification with changed product IDs
     *
     * @param array $productIds Array of product IDs that changed
     * @param int $storeId Store ID
     * @param int $versionId Current changelog version ID
     * @param bool $changesOnly True when the change filter kept only products whose indexed data changed
     * @return bool True on success, false on failure
     */
    public function notify(array $productIds, int $storeId, int $versionId, bool $changesOnly = false): bool
    {
        if (empty($productIds)) {
            $this->logger->debug('BradSearch: No products to notify');
            return true;
        }

        $webhookUrl = $this->getWebhookUrl($storeId);
        $secureToken = $this->getSecureToken($storeId);
        $this->refused = false;
        $this->rateLimitWait = null;

        if (empty($webhookUrl)) {
            $this->refused = true;
            $this->logger->warning('BradSearch: Webhook URL not configured', [
                'store_id' => $storeId
            ]);
            return false;
        }

        $payload = [
            'product_ids' => $productIds,
        ];

        try {
            $this->setupCurl($secureToken);
            // Always set, never only added: the Curl client is shared, so a header from an earlier push stays.
            $this->curl->addHeader(self::HEADER_CHANGES_ONLY, $changesOnly ? '1' : '0');
            $this->curl->post($webhookUrl, json_encode($payload));

            $statusCode = $this->curl->getStatus();
            $responseBody = $this->curl->getBody();

            if ($statusCode >= 200 && $statusCode < 300) {
                $this->logger->info('BradSearch: Webhook notification sent successfully', [
                    'store_id' => $storeId,
                    'product_count' => count($productIds),
                    'version_id' => $versionId,
                    'status_code' => $statusCode
                ]);
                return true;
            }

            $this->refused = $statusCode >= 400 && $statusCode < 500;
            if ($statusCode === 429) {
                $this->rateLimitWait = $this->retryAfter();
            }
            $this->logger->error('BradSearch: Webhook notification failed', [
                'store_id' => $storeId,
                'product_count' => count($productIds),
                'status_code' => $statusCode,
                'response' => substr($responseBody, 0, 500)
            ]);
            return false;
        } catch (\Exception $e) {
            // curl's own words for a connection that was never made; the client passes on no error number.
            $this->refused = preg_match('/^(Could not resolve|Failed to connect)/i', $e->getMessage()) === 1;
            $this->logger->error('BradSearch: Webhook notification exception', [
                'store_id' => $storeId,
                'product_count' => count($productIds),
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * @return int Seconds: Retry-After is a number of them or a date
     */
    private function retryAfter(): int
    {
        $value = trim((string)(array_change_key_case($this->curl->getHeaders())['retry-after'] ?? ''));
        if (ctype_digit($value)) {
            return (int)$value;
        }
        $time = $value === '' ? false : strtotime($value);

        return $time === false ? self::RATE_LIMIT_WAIT : max(0, $time - time());
    }

    /**
     * Setup curl client with headers and options
     *
     * @param string|null $secureToken
     * @return void
     */
    private function setupCurl(?string $secureToken): void
    {
        $this->curl->addHeader('Content-Type', 'application/json');
        $this->curl->addHeader('Accept', 'application/json');

        if (!empty($secureToken)) {
            $this->curl->addHeader('Authorization', 'Bearer ' . $secureToken);
        }

        $this->curl->setOption(CURLOPT_TIMEOUT, self::TIMEOUT);
        $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        $this->curl->setOption(CURLOPT_RETURNTRANSFER, true);
    }

    /**
     * Get webhook URL from configuration
     *
     * @param int $storeId
     * @return string|null
     */
    private function getWebhookUrl(int $storeId): ?string
    {
        return $this->scopeConfig->getValue(
            self::CONFIG_PATH_WEBHOOK_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Get secure token from configuration
     *
     * @param int $storeId
     * @return string|null
     */
    private function getSecureToken(int $storeId): ?string
    {
        $encryptedToken = $this->scopeConfig->getValue(
            self::CONFIG_PATH_SECURE_TOKEN,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($encryptedToken === null) {
            return null;
        }

        return $this->encryptor->decrypt($encryptedToken);
    }
}
