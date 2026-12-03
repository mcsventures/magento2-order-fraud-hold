<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\ViewModel;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Mconnect\OrderFraudHold\Model\Config;
use Mconnect\OrderFraudHold\Model\Processor;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score as ScoreResource;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score\Collection;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score\CollectionFactory;

class Review implements ArgumentInterface
{
    public const PAGE_SIZE = 50;

    public const FILTERS = ['flagged', 'held', 'all', 'waiting', 'errors'];

    /** @var CollectionFactory */
    private $collectionFactory;

    /** @var RequestInterface */
    private $request;

    /** @var UrlInterface */
    private $urlBuilder;

    /** @var TimezoneInterface */
    private $timezone;

    /** @var Config */
    private $config;

    /** @var Collection|null */
    private $collection;

    public function __construct(
        CollectionFactory $collectionFactory,
        RequestInterface $request,
        UrlInterface $urlBuilder,
        TimezoneInterface $timezone,
        Config $config
    ) {
        $this->collectionFactory = $collectionFactory;
        $this->request = $request;
        $this->urlBuilder = $urlBuilder;
        $this->timezone = $timezone;
        $this->config = $config;
    }

    public function isModuleEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    public function isHoldEnabled(): bool
    {
        return $this->config->isHoldEnabled();
    }

    public function getFlagThreshold(): int
    {
        return $this->config->getFlagThreshold();
    }

    public function getHoldThreshold(): int
    {
        return $this->config->getHoldThreshold();
    }

    /**
     * @return array<string, string>
     */
    public function getFilterLabels(): array
    {
        return [
            'flagged' => (string)__('Flagged (score %1 or more)', $this->config->getFlagThreshold()),
            'held' => (string)__('Held'),
            'all' => (string)__('All scored'),
            'waiting' => (string)__('Waiting for cron'),
            'errors' => (string)__('Errors'),
        ];
    }

    public function getFilter(): string
    {
        $value = (string)$this->request->getParam('show', 'flagged');
        return in_array($value, self::FILTERS, true) ? $value : 'flagged';
    }

    public function getCurrentPage(): int
    {
        $page = (int)$this->request->getParam('p', 1);
        $last = $this->getLastPage();
        if ($page < 1) {
            return 1;
        }
        return $page > $last ? $last : $page;
    }

    public function getTotal(): int
    {
        return (int)$this->getBaseCollection()->getSize();
    }

    public function getLastPage(): int
    {
        return max(1, (int)ceil($this->getTotal() / self::PAGE_SIZE));
    }

    public function getRows(): Collection
    {
        $collection = $this->getBaseCollection();
        $collection->setPageSize(self::PAGE_SIZE);
        $collection->setCurPage($this->getCurrentPage());
        return $collection;
    }

    public function getPageUrl(int $page, ?string $filter = null): string
    {
        return $this->urlBuilder->getUrl('mconnect_fraudhold/review/index', [
            '_query' => ['p' => $page, 'show' => $filter === null ? $this->getFilter() : $filter],
        ]);
    }

    public function getOrderUrl(int $orderId): string
    {
        return $this->urlBuilder->getUrl('sales/order/view', ['order_id' => $orderId]);
    }

    public function getActionLabel(string $action): string
    {
        $labels = [
            Processor::ACTION_NONE => __('None'),
            Processor::ACTION_FLAGGED => __('Flagged'),
            Processor::ACTION_HELD => __('Held'),
            Processor::ACTION_HOLD_SKIPPED => __('Flagged, hold not possible'),
            Processor::ACTION_STALE => __('No action, too old'),
            Processor::ACTION_FAILED => __('Action failed, see log'),
            'error' => __('Error'),
        ];
        return isset($labels[$action]) ? (string)$labels[$action] : ($action !== '' ? $action : '-');
    }

    public function formatDate(?string $utc): string
    {
        if (!$utc) {
            return '';
        }
        try {
            return (string)$this->timezone->formatDateTime(
                new \DateTime($utc, new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            );
        } catch (\Throwable $e) {
            return $utc . ' UTC';
        }
    }

    private function getBaseCollection(): Collection
    {
        if ($this->collection === null) {
            $collection = $this->collectionFactory->create();
            switch ($this->getFilter()) {
                case 'held':
                    $collection->addFieldToFilter('action', Processor::ACTION_HELD);
                    break;
                case 'all':
                    $collection->addFieldToFilter('status', ScoreResource::STATUS_SCORED);
                    break;
                case 'waiting':
                    $collection->addFieldToFilter('status', ScoreResource::STATUS_WAITING);
                    break;
                case 'errors':
                    $collection->addFieldToFilter('status', ScoreResource::STATUS_ERROR);
                    break;
                default:
                    $collection->addFieldToFilter('status', ScoreResource::STATUS_SCORED);
                    $collection->addFieldToFilter('score', ['gteq' => $this->config->getFlagThreshold()]);
            }
            $collection->setOrder('entity_id', Collection::SORT_ORDER_DESC);
            $this->collection = $collection;
        }
        return $this->collection;
    }
}
