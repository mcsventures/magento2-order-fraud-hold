<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Cron;

use Mconnect\OrderFraudHold\Model\Config;
use Mconnect\OrderFraudHold\Model\Processor;
use Psr\Log\LoggerInterface;

/**
 * Every minute: score up to 200 waiting orders within a 25 second budget.
 */
class ProcessQueue
{
    private const BATCH = 200;
    private const TIME_BUDGET = 25;

    /** @var Config */
    private $config;

    /** @var Processor */
    private $processor;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Config $config, Processor $processor, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->processor = $processor;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }
        try {
            $this->processor->processQueue(self::BATCH, self::TIME_BUDGET);
        } catch (\Throwable $e) {
            $this->logger->error('Queue run failed: ' . $e->getMessage());
        }
    }
}
