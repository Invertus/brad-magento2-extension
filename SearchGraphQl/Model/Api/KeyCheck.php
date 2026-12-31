<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Model\Api;

use BradSearch\SearchGraphQl\Model\Api\Auth\ApiKeyValidator;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

/**
 * Asks BradSearch about the private API keys saved for store views
 */
class KeyCheck
{
    public const NO_KEY = 'no_key';
    public const CONNECTED = 'connected';
    public const INVALID_KEY = 'invalid_key';
    public const TOO_MANY_ATTEMPTS = 'too_many_attempts';
    public const UNREACHABLE = 'unreachable';

    private const CONFIG_PATH_DASHBOARD_URL = 'bradsearch_search/general/dashboard_url';
    private const HEALTH_PATH = '/api/plugin/magento/health';

    private const CONNECT_TIMEOUT = 3;
    private const TIMEOUT = 5;

    /**
     * No new call starts after this many seconds
     */
    private const TIME_BUDGET = 10;

    /**
     * @var ApiKeyValidator
     */
    private ApiKeyValidator $apiKeyValidator;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var Curl
     */
    private Curl $curl;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param ApiKeyValidator $apiKeyValidator
     * @param ScopeConfigInterface $scopeConfig
     * @param Curl $curl
     * @param LoggerInterface $logger
     */
    public function __construct(
        ApiKeyValidator $apiKeyValidator,
        ScopeConfigInterface $scopeConfig,
        Curl $curl,
        LoggerInterface $logger
    ) {
        $this->apiKeyValidator = $apiKeyValidator;
        $this->scopeConfig = $scopeConfig;
        $this->curl = $curl;
        $this->logger = $logger;
    }

    /**
     * Check every different key of the store views once
     *
     * @param StoreInterface[] $stores
     * @return array<int, array<string, mixed>> One result per key, never with the key itself
     */
    public function check(array $stores): array
    {
        /** @var array<int|string, array<string, mixed>> $results */
        $results = [];
        foreach ($stores as $store) {
            $storeId = (int)$store->getId();
            $key = (string)$this->apiKeyValidator->getConfiguredApiKey($storeId);
            $label = $store->getName() . ' (' . $store->getCode() . ')';

            $results[$key]['store_views'][] = $label;
            if ($key !== '' && !$this->apiKeyValidator->isEnabled($storeId)) {
                $results[$key]['endpoint_off'][] = $label;
            }
        }

        $deadline = microtime(true) + self::TIME_BUDGET;
        $isAnswering = true;
        foreach ($results as $key => $result) {
            $key = (string)$key;
            $isReadable = preg_match('/^[\x21-\x7E]+$/D', $key) === 1;
            $answer = null;
            if ($key === '') {
                $answer = ['state' => self::NO_KEY];
            } elseif (!$isReadable) {
                // Not a key BradSearch gives out, and not safe in a header.
                $answer = ['state' => self::INVALID_KEY];
            } elseif ($isAnswering && microtime(true) < $deadline) {
                $answer = $this->ask($key);
                $isAnswering = $answer !== null;
            }

            $results[$key] = ($answer ?? ['state' => self::UNREACHABLE]) + $result + [
                'endpoint_off' => [],
                'last4' => $isReadable && strlen($key) > 8 ? substr($key, -4) : '',
                'store_name' => null,
                'setup_finished' => null,
                'dashboard_url' => $this->dashboardUrl(),
            ];
        }

        return array_values($results);
    }

    /**
     * Ask BradSearch about one key
     *
     * @param string $key
     * @return array<string, mixed>|null Null when no answer came
     */
    private function ask(string $key): ?array
    {
        try {
            $this->curl->addHeader('Accept', 'application/json');
            $this->curl->addHeader('Authorization', 'Bearer ' . $key);
            $this->curl->setOption(CURLOPT_TIMEOUT, self::TIMEOUT);
            $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
            $this->curl->get($this->dashboardUrl() . self::HEALTH_PATH);

            $status = $this->curl->getStatus();
            $body = json_decode((string)$this->curl->getBody(), true);
        } catch (\Exception $e) {
            $this->logger->warning('BradSearch: API key check got no answer', ['error' => $e->getMessage()]);
            return null;
        }

        if ($status === 401) {
            return ['state' => self::INVALID_KEY];
        }
        if ($status === 429) {
            return ['state' => self::TOO_MANY_ATTEMPTS];
        }
        if ($status !== 200 || !is_array($body) || ($body['status'] ?? null) !== 'ok') {
            $this->logger->warning('BradSearch: Unexpected answer to the API key check', ['status_code' => $status]);
            return ['state' => self::UNREACHABLE];
        }

        // An older BradSearch sends none of these three.
        $answer = ['state' => self::CONNECTED];
        if (is_string($body['store_name'] ?? null)) {
            $answer['store_name'] = $body['store_name'];
        }
        if (is_bool($body['setup_finished'] ?? null)) {
            $answer['setup_finished'] = $body['setup_finished'];
        }
        if (is_string($body['dashboard_url'] ?? null) && preg_match('#^https?://[^/]#i', $body['dashboard_url'])) {
            $answer['dashboard_url'] = $body['dashboard_url'];
        }

        return $answer;
    }

    /**
     * Address of the BradSearch dashboard, which also answers the key check
     *
     * @return string
     */
    private function dashboardUrl(): string
    {
        return rtrim((string)$this->scopeConfig->getValue(self::CONFIG_PATH_DASHBOARD_URL), '/');
    }
}
