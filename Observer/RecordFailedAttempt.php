<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Mconnect\OrderFraudHold\Model\QueueWriter;

/**
 * sales_model_service_quote_submit_failure, payload ['order', 'quote', 'exception']
 * (Magento\Quote\Model\QuoteManagement::rollbackAddresses()). Core rethrows any exception
 * from this event, so nothing may escape this observer.
 */
class RecordFailedAttempt implements ObserverInterface
{
    /** @var QueueWriter */
    private $queueWriter;

    public function __construct(QueueWriter $queueWriter)
    {
        $this->queueWriter = $queueWriter;
    }

    public function execute(Observer $observer)
    {
        try {
            $quote = $observer->getEvent()->getData('quote');
            if ($quote instanceof Quote) {
                $this->queueWriter->recordFailure($quote);
            }
        } catch (\Throwable $e) {
            // Never change the outcome of order placement.
        }
    }
}
