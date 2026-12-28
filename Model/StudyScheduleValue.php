<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class StudyScheduleValue extends Value
{
    public function beforeSave(): static
    {
        $value = $this->getValue();
        if (is_string($value) && trim($value) === '') {
            return parent::beforeSave();
        }
        if (!is_string($value) || $this->getScope() !== ScopeInterface::SCOPE_STORES
            || StudySchedule::parse($value, (int)$this->getScopeId()) === null
        ) {
            throw new LocalizedException(__(
                'Enter a valid schedule for this store view with unique study IDs and no overlapping studies on the same product.'
            ));
        }
        return parent::beforeSave();
    }
}
