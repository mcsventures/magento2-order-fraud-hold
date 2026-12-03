<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model\ResourceModel\Score;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score as ScoreResource;
use Mconnect\OrderFraudHold\Model\Score;

class Collection extends AbstractCollection
{
    /**
     * @var string
     */
    protected $_idFieldName = 'entity_id';

    protected function _construct()
    {
        $this->_init(Score::class, ScoreResource::class);
    }
}
