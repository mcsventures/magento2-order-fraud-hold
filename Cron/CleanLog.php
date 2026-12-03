<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Cron;

use Mconnect\OrderFraudHold\Model\Config;
use Mconnect\OrderFraudHold\Model\ResourceModel\Attempt as AttemptResource;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score as ScoreResource;
use Psr\Log\LoggerInterface;

/**
 * Daily: delete old score rows and old failed attempts, 1,000 rows at a time.
 * Runs even when the module is switched off, so the tables do not keep old data.
 */
class CleanLog
{
    /** @var Config */
    private $config;

    /** @var ScoreResource */
    private $scoreResource;

    /** @var AttemptResource */
    private $attemptResource;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Config $config,
        ScoreResource $scoreResource,
        AttemptResource $attemptResource,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->scoreResource = $scoreResource;
        $this->attemptResource = $attemptResource;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        try {
            $now = time();
            $scoresBefore = gmdate('Y-m-d H:i:s', $now - $this->config->getRetentionDays() * 86400);
            $deletedScores = $this->scoreResource->deleteOlderThan($scoresBefore);

            // Keep attempts at least as long as the failed attempts window plus one day.
            $windowDays = (int)ceil($this->config->getRuleInt('failed', 'minutes', 60) / 1440) + 1;
            $days = max($this->config->getAttemptRetentionDays(), $windowDays);
            $attemptsBefore = gmdate('Y-m-d H:i:s', $now - $days * 86400);
            $deletedAttempts = $this->attemptResource->deleteOlderThan($attemptsBefore);

            if ($deletedScores > 0 || $deletedAttempts > 0) {
                $this->logger->info('Old rows removed', ['scores' => $deletedScores, 'attempts' => $deletedAttempts]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Cleanup failed: ' . $e->getMessage());
        }
    }
}
