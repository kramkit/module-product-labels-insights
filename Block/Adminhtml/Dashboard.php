<?php
declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Block\Adminhtml;

use KramKit\ProductLabels\Model\Storage\Access;
use KramKit\ProductLabelsInsights\Model\AdminStudies;
use KramKit\ProductLabelsInsights\Model\Config;
use KramKit\ProductLabelsInsights\Model\MetricStore;
use KramKit\ProductLabelsInsights\Model\Study;
use KramKit\ProductLabelsInsights\Model\StudyResult;
use KramKit\ProductLabelsInsights\Model\StudySchedule;
use Magento\Backend\Block\Template;
use Magento\Store\Model\StoreManagerInterface;

class Dashboard extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly StoreManagerInterface $stores,
        private readonly Access $access,
        private readonly Config $config,
        private readonly MetricStore $metrics,
        private readonly AdminStudies $studies,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function stores(): array
    {
        $allowed = [];
        foreach ($this->stores->getStores() as $store) {
            if ($this->access->allows([(int)$store->getId()])) {
                $allowed[(int)$store->getId()] = $store->getWebsite()->getName() . ' / ' . $store->getName();
            }
        }
        return $allowed;
    }

    public function selected(array $stores): int
    {
        $id = (int)$this->getRequest()->getParam('store');
        return isset($stores[$id]) ? $id : 0;
    }

    public function enabled(int $store): bool
    {
        return $this->config->enabled($store);
    }

    public function schedule(int $store): ?StudySchedule
    {
        return $this->config->schedule($store);
    }

    public function revision(int $store): ?string
    {
        $raw = $this->studies->raw($store);
        return $raw === $this->config->rawSchedule($store) ? hash('sha256', $raw) : null;
    }

    public function observed(int $store): array
    {
        return array_values(array_filter($this->metrics->totals($store, '', gmdate('Y-m-d', time() - 13 * 86400)),
            static fn ($row) => (int)$row['impression'] >= StudyResult::EXPORT_MINIMUM));
    }

    public function result(int $store, Study $study): array
    {
        $rows = $this->metrics->totals($store, $study->digest(), gmdate('Y-m-d', $study->start));
        return StudyResult::build($study, $rows, time());
    }

    public function canManage(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductLabelsInsights::manage')
            && $this->_authorization->isAllowed('KramKit_ProductLabels::publish');
    }
}
