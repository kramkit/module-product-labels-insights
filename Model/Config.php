<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Config
{
    private const STUDY_PATH = 'kramkit_productlabels/insights/study';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function enabled(int $store): bool
    {
        return $store > 0
            && $this->config->isSetFlag('kramkit_productlabels/general/enabled', ScopeInterface::SCOPE_STORE, $store)
            && $this->config->isSetFlag('kramkit_productlabels/insights/enabled', ScopeInterface::SCOPE_STORE, $store);
    }

    public function rawSchedule(int $store): string
    {
        return (string)$this->config->getValue(self::STUDY_PATH, ScopeInterface::SCOPE_STORE, $store);
    }

    public function schedule(int $store): ?StudySchedule
    {
        $value = (string)$this->config->getValue(
            self::STUDY_PATH,
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $schedule = StudySchedule::parse($value, $store);
        if ($schedule?->legacy) {
            // An inherited beta definition has no store binding. Require a store override.
            $website = (int)$this->stores->getStore($store)->getWebsiteId();
            if ($value === (string)$this->config->getValue(self::STUDY_PATH, ScopeInterface::SCOPE_WEBSITE, $website)) {
                return null;
            }
        }
        return $schedule;
    }
}
