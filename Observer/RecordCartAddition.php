<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Observer;

use KramKit\ProductLabelsInsights\Model\CartAttribution;
use KramKit\ProductLabelsInsights\Model\Config;
use KramKit\ProductLabelsInsights\Model\MetricStore;
use KramKit\ProductLabelsInsights\Model\RequestContext;
use KramKit\ProductLabelsInsights\Model\Ticket;
use Magento\Checkout\Model\Session;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class RecordCartAddition implements ObserverInterface
{
    public function __construct(
        private readonly CartAttribution $attribution,
        private readonly RequestContext $context,
        private readonly Config $config,
        private readonly Ticket $tickets,
        private readonly MetricStore $metrics,
        private readonly Session $checkout,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        $tickets = $this->attribution->take();
        if (!$tickets) {
            return;
        }
        try {
            $store = $this->context->enabledStore();
            $product = (int)$observer->getEvent()->getProduct()?->getId();
            if ($store === null || $product <= 0 || $this->checkout->getQuote()->getHasError()) {
                return;
            }
            $schedule = $this->config->schedule($store);
            $now = time();
            foreach ($tickets as $ticket) {
                $claims = $this->tickets->read($ticket, $store, $now, $schedule);
                if ($claims && $claims['product'] === $product) {
                    $this->metrics->record($claims, 'cart');
                }
            }
        } catch (Throwable) {
            $this->logger->warning('Product Label Insights could not measure a completed cart addition.');
        }
    }
}
