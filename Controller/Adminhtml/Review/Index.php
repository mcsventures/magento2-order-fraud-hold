<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Controller\Adminhtml\Review;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Mconnect_OrderFraudHold::review';

    public function execute(): ResultInterface
    {
        /** @var \Magento\Backend\Model\View\Result\Page $resultPage */
        $resultPage = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $resultPage->setActiveMenu('Mconnect_OrderFraudHold::review');
        $resultPage->getConfig()->getTitle()->prepend(__('Fraud Hold Review'));
        return $resultPage;
    }
}
