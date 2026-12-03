<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Mconnect\OrderFraudHold\Model\QueueWriter;

/**
 * sales_model_service_quote_submit_success, payload ['order' => Order, 'quote' => Quote]
 * (dispatched in Magento\Quote\Model\QuoteManagement::submitQuote() after the order is placed and saved).
 * An exception here would cancel the order, so QueueWriter catches everything.
 */
class QueueOrder implements ObserverInterface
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
            $order = $observer->getEvent()->getData('order');
            if ($order instanceof OrderInterface) {
                $this->queueWriter->queueOrder($order);
            }
        } catch (\Throwable $e) {
            // Never break order placement.
        }
    }
}
