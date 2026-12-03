<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model\ResourceModel;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * mconnect_order_fraud_score. One row per order: queued on the storefront, scored by cron.
 * All dates are UTC ("Y-m-d H:i:s"), written explicitly by this module.
 */
class Score extends AbstractDb
{
    public const TABLE = 'mconnect_order_fraud_score';

    public const STATUS_WAITING = 0;
    public const STATUS_SCORED = 1;
    public const STATUS_ERROR = 2;

    /**
     * @var string
     */
    protected $connectionName = 'sales';

    protected function _construct()
    {
        $this->_init(self::TABLE, 'entity_id');
    }

    /**
     * Insert a waiting row. A second call for the same order changes nothing.
     *
     * @param array<string, mixed> $data
     */
    public function queue(array $data): void
    {
        $this->getConnection()->insertOnDuplicate($this->getMainTable(), $data, ['order_id']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchWaiting(int $limit): array
    {
        $connection = $this->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($this->getMainTable())
                ->where('status = ?', self::STATUS_WAITING)
                ->order('entity_id ASC')
                ->limit($limit)
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getByOrderId(int $orderId): ?array
    {
        $connection = $this->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->getMainTable())->where('order_id = ?', $orderId)->limit(1)
        );
        return $row ?: null;
    }

    public function markScored(int $entityId, int $score, string $reasons, string $action, string $nowUtc): void
    {
        $this->getConnection()->update(
            $this->getMainTable(),
            [
                'status' => self::STATUS_SCORED,
                'score' => min($score, 65535),
                'reasons' => $reasons,
                'action' => $action,
                'scored_at' => $nowUtc,
            ],
            ['entity_id = ?' => $entityId]
        );
    }

    public function markError(int $entityId, string $message, string $nowUtc): void
    {
        $this->getConnection()->update(
            $this->getMainTable(),
            [
                'status' => self::STATUS_ERROR,
                'reasons' => mb_substr($message, 0, 1000),
                'action' => 'error',
                'scored_at' => $nowUtc,
            ],
            ['entity_id = ?' => $entityId]
        );
    }

    public function updateAction(int $entityId, string $action): void
    {
        $this->getConnection()->update($this->getMainTable(), ['action' => $action], ['entity_id = ?' => $entityId]);
    }

    /** Orders from this IP in [since, until], not counting the order itself. */
    public function countRecentByIp(string $ip, string $sinceUtc, string $untilUtc, int $excludeOrderId): int
    {
        return $this->countRecent('ip', $ip, $sinceUtc, $untilUtc, $excludeOrderId);
    }

    /** Orders from this email in [since, until], not counting the order itself. */
    public function countRecentByEmail(string $email, string $sinceUtc, string $untilUtc, int $excludeOrderId): int
    {
        return $this->countRecent('customer_email', $email, $sinceUtc, $untilUtc, $excludeOrderId);
    }

    /** True when this module saw an earlier order with the same email (any time before $untilUtc). */
    public function hasEarlierEmailOrder(string $email, string $untilUtc, int $excludeOrderId): bool
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['entity_id'])
            ->where('customer_email = ?', $email)
            ->where('created_at <= ?', $untilUtc)
            ->where('order_id <> ?', $excludeOrderId)
            ->limit(1);
        return (bool)$connection->fetchOne($select);
    }

    /** Earlier orders of a registered customer in sales_order (indexed on customer_id). */
    public function countEarlierCustomerOrders(int $customerId, int $orderId): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getTable('sales_order'), ['cnt' => new Expression('COUNT(*)')])
            ->where('customer_id = ?', $customerId)
            ->where('entity_id < ?', $orderId);
        return (int)$connection->fetchOne($select);
    }

    public function deleteOlderThan(string $beforeUtc, int $batchSize = 1000, int $maxBatches = 1000): int
    {
        $connection = $this->getConnection();
        $table = $this->getMainTable();
        $deleted = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($table, ['entity_id'])
                    ->where('created_at < ?', $beforeUtc)
                    ->order('entity_id ASC')
                    ->limit($batchSize)
            );
            if (!$ids) {
                break;
            }
            $deleted += (int)$connection->delete($table, ['entity_id IN (?)' => $ids]);
            if (count($ids) < $batchSize) {
                break;
            }
        }
        return $deleted;
    }

    private function countRecent(string $column, string $value, string $sinceUtc, string $untilUtc, int $excludeOrderId): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['cnt' => new Expression('COUNT(*)')])
            ->where($column . ' = ?', $value)
            ->where('created_at >= ?', $sinceUtc)
            ->where('created_at <= ?', $untilUtc)
            ->where('order_id <> ?', $excludeOrderId);
        return (int)$connection->fetchOne($select);
    }
}
