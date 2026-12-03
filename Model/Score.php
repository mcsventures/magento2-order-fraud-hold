<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model;

use Magento\Framework\Model\AbstractModel;

class Score extends AbstractModel
{
    protected function _construct()
    {
        $this->_init(ResourceModel\Score::class);
    }
}
