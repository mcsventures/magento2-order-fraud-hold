<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Mconnect\OrderFraudHold\Model\ResourceModel\Attempt as AttemptResource;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score as ScoreResource;
use Psr\Log\LoggerInterface;

/**
 * Runs inside the order placement request. It only writes one small row and never throws.
 */
class QueueWriter
{
    /** @var Config */
    private $config;

    /** @var ScoreResource */
    private $scoreResource;

    /** @var AttemptResource */
    private $attemptResource;

    /** @var RemoteAddress */
    private $remoteAddress;

    /** @var State */
    private $appState;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Config $config,
        ScoreResource $scoreResource,
        AttemptResource $attemptResource,
        RemoteAddress $remoteAddress,
        State $appState,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->scoreResource = $scoreResource;
        $this->attemptResource = $attemptResource;
        $this->remoteAddress = $remoteAddress;
        $this->appState = $appState;
        $this->logger = $logger;
    }

    public function queueOrder(OrderInterface $order): void
    {
        try {
            if (!$this->config->isEnabled() || !$this->isAllowedArea()) {
                return;
            }
            $orderId = (int)$order->getEntityId();
            if ($orderId <= 0) {
                return;
            }
            $ip = $this->cut((string)$order->getRemoteIp(), 45);
            if ($ip === '') {
                $ip = $this->currentIp();
            }
            $customerId = (int)$order->getCustomerId();
            $quoteId = (int)$order->getQuoteId();
            $this->scoreResource->queue([
                'order_id' => $orderId,
                'increment_id' => $this->cut((string)$order->getIncrementId(), 50),
                'store_id' => $order->getStoreId() !== null ? (int)$order->getStoreId() : null,
                'quote_id' => $quoteId > 0 ? $quoteId : null,
                'customer_id' => $customerId > 0 ? $customerId : null,
                'customer_email' => $this->cut(strtolower((string)$order->getCustomerEmail()), 255),
                'ip' => $ip,
                'base_grand_total' => (float)$order->getBaseGrandTotal(),
                'status' => ScoreResource::STATUS_WAITING,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $this->logError('Queue order failed: ' . $e->getMessage());
        }
    }

    public function recordFailure(Quote $quote): void
    {
        try {
            if (!$this->config->isEnabled() || !$this->config->isRuleEnabled('failed') || !$this->isAllowedArea()) {
                return;
            }
            $ip = $this->cut((string)$quote->getRemoteIp(), 45);
            if ($ip === '') {
                $ip = $this->currentIp();
            }
            $quoteId = (int)$quote->getId();
            $this->attemptResource->add(
                $quoteId > 0 ? $quoteId : null,
                $this->cut(strtolower((string)$quote->getCustomerEmail()), 255),
                $ip,
                gmdate('Y-m-d H:i:s')
            );
        } catch (\Throwable $e) {
            $this->logError('Record failed attempt failed: ' . $e->getMessage());
        }
    }

    private function isAllowedArea(): bool
    {
        try {
            $area = $this->appState->getAreaCode();
        } catch (\Throwable $e) {
            return true;
        }
        return $area !== Area::AREA_ADMINHTML || $this->config->scoreAdminOrders();
    }

    private function currentIp(): string
    {
        $ip = $this->remoteAddress->getRemoteAddress();
        return is_string($ip) ? $this->cut($ip, 45) : '';
    }

    private function cut(string $value, int $length): string
    {
        return (string)mb_substr(trim($value), 0, $length, 'UTF-8');
    }

    private function logError(string $message): void
    {
        try {
            $this->logger->error($message);
        } catch (\Throwable $ignored) {
            // Never break order placement.
        }
    }
}
