<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Plugin;

use KramKit\ProductLabelsInsights\Model\CartAttribution;
use Magento\Checkout\Controller\Cart\Add;
use Magento\Framework\App\Request\Http;

class StripCartAttribution
{
    public function __construct(
        private readonly Http $request,
        private readonly CartAttribution $attribution
    ) {
    }

    public function aroundExecute(Add $subject, callable $proceed): mixed
    {
        if ($this->request->getParam(CartAttribution::PARAMETER) === null) {
            return $proceed();
        }
        $this->attribution->begin($this->request);
        try {
            return $proceed();
        } finally {
            $this->attribution->take();
        }
    }
}
