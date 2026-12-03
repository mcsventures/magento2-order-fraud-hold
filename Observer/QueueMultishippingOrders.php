<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Mconnect\OrderFraudHold\Model\QueueWriter;

/**
 * checkout_submit_all_after. Only the multishipping payload ['orders' => Order[], 'quote' => Quote]
 * (Magento\Multishipping\Model\Checkout\Type\Multishipping::createOrders()) is handled here,
 * because multishipping does not go through QuoteManagement::submitQuote(). Single orders
 * are queued by QueueOrder; a second queue call for the same order changes nothing.
 */
class QueueMultishippingOrders implements ObserverInterface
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
            $orders = $observer->getEvent()->getData('orders');
            if (!is_array($orders)) {
                return;
            }
            foreach ($orders as $order) {
                if ($order instanceof OrderInterface && $order->getEntityId()) {
                    $this->queueWriter->queueOrder($order);
                }
            }
        } catch (\Throwable $e) {
            // Never break order placement.
        }
    }
}
