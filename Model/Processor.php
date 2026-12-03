<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\GridInterface;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score as ScoreResource;
use Psr\Log\LoggerInterface;

/**
 * Scores waiting orders, then flags or holds them. Runs from cron and from the CLI command.
 */
class Processor
{
    public const ACTION_NONE = 'none';
    public const ACTION_FLAGGED = 'flagged';
    public const ACTION_HELD = 'held';
    public const ACTION_HOLD_SKIPPED = 'hold_skipped';
    public const ACTION_STALE = 'stale';
    public const ACTION_FAILED = 'action_failed';

    /** Orders queued longer ago than this are scored but never flagged or held. */
    public const MAX_ACTION_AGE = 86400;

    private const LOCK_NAME = 'mconnect_order_fraud_hold_queue';
    private const HOLDABLE_STATES = [Order::STATE_NEW, Order::STATE_PROCESSING];

    /** @var Config */
    private $config;

    /** @var ScoreResource */
    private $scoreResource;

    /** @var Scorer */
    private $scorer;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var SearchCriteriaBuilder */
    private $searchCriteriaBuilder;

    /** @var GridInterface */
    private $orderGrid;

    /** @var AlertSender */
    private $alertSender;

    /** @var LockManagerInterface */
    private $lockManager;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Config $config,
        ScoreResource $scoreResource,
        Scorer $scorer,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        GridInterface $orderGrid,
        AlertSender $alertSender,
        LockManagerInterface $lockManager,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->scoreResource = $scoreResource;
        $this->scorer = $scorer;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->orderGrid = $orderGrid;
        $this->alertSender = $alertSender;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
    }

    /**
     * @return array<string, int> counts per action, plus 'processed' and 'errors'; 'locked' => 1 when another run is busy
     */
    public function processQueue(int $limit = 200, int $timeBudgetSeconds = 25): array
    {
        $stats = ['processed' => 0, 'errors' => 0];
        if (!$this->config->isEnabled()) {
            return $stats;
        }
        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            $stats['locked'] = 1;
            return $stats;
        }
        try {
            $started = microtime(true);
            foreach ($this->scoreResource->fetchWaiting($limit) as $row) {
                if (microtime(true) - $started > $timeBudgetSeconds) {
                    break;
                }
                try {
                    $action = $this->processRow($row);
                } catch (\Throwable $e) {
                    $action = '';
                    $this->logger->error('Processing failed: ' . $e->getMessage(), ['order_id' => $row['order_id']]);
                    try {
                        $this->scoreResource->markError((int)$row['entity_id'], 'Processing failed', gmdate('Y-m-d H:i:s'));
                    } catch (\Throwable $ignored) {
                        // The next run tries this row again.
                    }
                }
                $stats['processed']++;
                if ($action === '') {
                    $stats['errors']++;
                } else {
                    $stats[$action] = ($stats[$action] ?? 0) + 1;
                }
            }
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
        return $stats;
    }

    /**
     * Read-only score for one order. Changes nothing.
     *
     * @return array{order:OrderInterface, score:int, reasons:string[], row:array<string, mixed>|null}
     * @throws NoSuchEntityException
     */
    public function preview(string $incrementId): array
    {
        $criteria = $this->searchCriteriaBuilder
            ->addFilter('increment_id', $incrementId)
            ->setPageSize(1)
            ->create();
        $orders = $this->orderRepository->getList($criteria)->getItems();
        $order = $orders ? reset($orders) : null;
        if (!$order instanceof OrderInterface) {
            throw new NoSuchEntityException(__('No order with increment ID "%1".', $incrementId));
        }
        $row = $this->scoreResource->getByOrderId((int)$order->getEntityId());
        $context = $row ? $this->contextFromRow($row) : $this->contextFromOrder($order);
        $result = $this->scorer->score($order, $context);
        return ['order' => $order, 'score' => $result['score'], 'reasons' => $result['reasons'], 'row' => $row];
    }

    /**
     * @param array<string, mixed> $row
     * @return string action, or '' on error
     */
    private function processRow(array $row): string
    {
        $entityId = (int)$row['entity_id'];
        $orderId = (int)$row['order_id'];
        try {
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException $e) {
            $this->scoreResource->markError($entityId, 'Order no longer exists', gmdate('Y-m-d H:i:s'));
            return '';
        } catch (\Throwable $e) {
            $this->logger->error('Load order failed: ' . $e->getMessage(), ['order_id' => $orderId]);
            $this->scoreResource->markError($entityId, 'Load order failed: ' . $e->getMessage(), gmdate('Y-m-d H:i:s'));
            return '';
        }

        try {
            $context = $this->contextFromRow($row);
            $result = $this->scorer->score($order, $context);
        } catch (\Throwable $e) {
            $this->logger->error('Scoring failed: ' . $e->getMessage(), ['order_id' => $orderId]);
            $this->scoreResource->markError($entityId, 'Scoring failed: ' . $e->getMessage(), gmdate('Y-m-d H:i:s'));
            return '';
        }

        $score = (int)$result['score'];
        $reasons = $result['reasons'];
        $action = $this->decideAction($score, $context['created_at']);
        $comment = '';
        if (in_array($action, [self::ACTION_FLAGGED, self::ACTION_HELD], true)) {
            [$action, $comment] = $this->applyAction($order, $action, $score, $reasons);
        }

        $this->scoreResource->markScored($entityId, $score, implode("\n", $reasons), $action, gmdate('Y-m-d H:i:s'));
        $this->refreshGrid($orderId);

        if ($action !== self::ACTION_NONE && $action !== self::ACTION_STALE) {
            $this->logger->info('Order ' . $action, ['order' => $row['increment_id'], 'score' => $score]);
        }
        $this->maybeEmail($action, (string)$row['increment_id'], $score, $reasons, $comment, $context);
        return $action;
    }

    private function decideAction(int $score, string $createdAtUtc): string
    {
        $hold = $this->config->isHoldEnabled() && $score >= $this->config->getHoldThreshold();
        $flag = $this->config->isFlagEnabled() && $score >= $this->config->getFlagThreshold();
        if (!$hold && !$flag) {
            return self::ACTION_NONE;
        }
        $created = strtotime($createdAtUtc . ' UTC');
        if ($created !== false && time() - $created > self::MAX_ACTION_AGE) {
            return self::ACTION_STALE;
        }
        return $hold ? self::ACTION_HELD : self::ACTION_FLAGGED;
    }

    /**
     * @param string[] $reasons
     * @return array{0:string, 1:string} final action and the comment text
     */
    private function applyAction(OrderInterface $order, string $action, int $score, array $reasons): array
    {
        $note = 'Order flagged for review.';
        if ($action === self::ACTION_HELD) {
            $state = (string)$order->getState();
            $canHold = $order instanceof Order && in_array($state, self::HOLDABLE_STATES, true) && $order->canHold();
            if ($canHold) {
                $note = 'Order put on hold. Check it, then use Unhold on the order page to release it.';
            } else {
                $action = self::ACTION_HOLD_SKIPPED;
                $note = sprintf('Hold skipped because the order state is "%s". Order flagged for review.', $state);
            }
        }
        $comment = sprintf(
            'Fraud Hold score %d (%s). %s Reasons: %s.',
            $score,
            $this->thresholdText(),
            $note,
            $reasons ? implode('; ', $reasons) : '-'
        );

        try {
            if (!$order instanceof Order) {
                throw new LocalizedException(__('Unsupported order class %1', get_class($order)));
            }
            if ($action === self::ACTION_HELD) {
                $order->hold();
            }
            $history = $order->addCommentToStatusHistory($comment, false, false);
            $history->setIsCustomerNotified(false);
            $this->orderRepository->save($order);
        } catch (\Throwable $e) {
            $this->logger->error('Flag or hold failed: ' . $e->getMessage(), ['order' => $order->getIncrementId()]);
            return [self::ACTION_FAILED, $comment];
        }
        return [$action, $comment];
    }

    private function thresholdText(): string
    {
        $parts = [];
        if ($this->config->isFlagEnabled()) {
            $parts[] = 'flag at ' . $this->config->getFlagThreshold();
        }
        if ($this->config->isHoldEnabled()) {
            $parts[] = 'hold at ' . $this->config->getHoldThreshold();
        }
        return $parts ? implode(', ', $parts) : 'no thresholds';
    }

    /**
     * @param string[] $reasons
     * @param array<string, mixed> $context
     */
    private function maybeEmail(string $action, string $incrementId, int $score, array $reasons, string $comment, array $context): void
    {
        if (!$this->config->isEmailEnabled()) {
            return;
        }
        if ($action === self::ACTION_HELD) {
            $text = 'The order was put on hold.';
        } elseif (in_array($action, [self::ACTION_FLAGGED, self::ACTION_HOLD_SKIPPED], true)
            && $this->config->isEmailFlaggedEnabled()
        ) {
            $text = $action === self::ACTION_FLAGGED
                ? 'The order was flagged for review. It was not put on hold.'
                : 'The order reached the hold score, but its state does not allow a hold. It was flagged for review.';
        } else {
            return;
        }
        $this->alertSender->send($incrementId, $score, $reasons, $text, (string)$context['email'], (string)$context['ip']);
    }

    private function refreshGrid(int $orderId): void
    {
        try {
            $this->orderGrid->refresh($orderId);
        } catch (\Throwable $e) {
            $this->logger->warning('Order grid refresh failed: ' . $e->getMessage(), ['order_id' => $orderId]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{order_id:int, quote_id:int, customer_id:int, email:string, ip:string, base_grand_total:float, created_at:string}
     */
    private function contextFromRow(array $row): array
    {
        return [
            'order_id' => (int)$row['order_id'],
            'quote_id' => (int)$row['quote_id'],
            'customer_id' => (int)$row['customer_id'],
            'email' => (string)$row['customer_email'],
            'ip' => (string)$row['ip'],
            'base_grand_total' => (float)$row['base_grand_total'],
            'created_at' => (string)$row['created_at'],
        ];
    }

    /**
     * @return array{order_id:int, quote_id:int, customer_id:int, email:string, ip:string, base_grand_total:float, created_at:string}
     */
    private function contextFromOrder(OrderInterface $order): array
    {
        return [
            'order_id' => (int)$order->getEntityId(),
            'quote_id' => (int)$order->getQuoteId(),
            'customer_id' => (int)$order->getCustomerId(),
            'email' => strtolower(trim((string)$order->getCustomerEmail())),
            'ip' => trim((string)$order->getRemoteIp()),
            'base_grand_total' => (float)$order->getBaseGrandTotal(),
            'created_at' => (string)$order->getCreatedAt(),
        ];
    }
}
