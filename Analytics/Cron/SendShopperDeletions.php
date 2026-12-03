<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Cron;

use BradSearch\Analytics\Model\ShopperDeletions\OutboxSender;
use Psr\Log\LoggerInterface;

class SendShopperDeletions
{
    // With the 10 s request timeout a run stays under 30 s.
    private const BUDGET_SECONDS = 20;

    /**
     * @var OutboxSender
     */
    private OutboxSender $sender;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param OutboxSender $sender
     * @param LoggerInterface $logger
     */
    public function __construct(OutboxSender $sender, LoggerInterface $logger)
    {
        $this->sender = $sender;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        try {
            $this->sender->sendDue(self::BUDGET_SECONDS);
        } catch (\Throwable $e) {
            $this->logger->warning('BradSearch: Customer deletion outbox run failed', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
            ]);
        }
    }
}
