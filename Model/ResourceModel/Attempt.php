<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model\ResourceModel;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * mconnect_order_fraud_attempt: one row per failed order submit (sales_model_service_quote_submit_failure).
 * Dates are UTC.
 */
class Attempt extends AbstractDb
{
    public const TABLE = 'mconnect_order_fraud_attempt';

    /**
     * @var string
     */
    protected $connectionName = 'sales';

    protected function _construct()
    {
        $this->_init(self::TABLE, 'entity_id');
    }

    public function add(?int $quoteId, string $email, string $ip, string $createdAtUtc): void
    {
        $this->getConnection()->insert($this->getMainTable(), [
            'quote_id' => $quoteId,
            'customer_email' => $email,
            'ip' => $ip,
            'created_at' => $createdAtUtc,
        ]);
    }

    /**
     * Failed attempts in [since, until] for the same cart, or from the same IP when $ip is not empty.
     */
    public function countRecent(?int $quoteId, string $ip, string $sinceUtc, string $untilUtc): int
    {
        $connection = $this->getConnection();
        $conditions = [];
        if ($quoteId) {
            $conditions[] = $connection->quoteInto('quote_id = ?', $quoteId);
        }
        if ($ip !== '') {
            $conditions[] = $connection->quoteInto('ip = ?', $ip);
        }
        if (!$conditions) {
            return 0;
        }
        $select = $connection->select()
            ->from($this->getMainTable(), ['cnt' => new Expression('COUNT(*)')])
            ->where(implode(' OR ', $conditions))
            ->where('created_at >= ?', $sinceUtc)
            ->where('created_at <= ?', $untilUtc);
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
}
