<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Controller\Measurement;

use JsonException;
use KramKit\ProductLabelsInsights\Model\Config;
use KramKit\ProductLabelsInsights\Model\MetricStore;
use KramKit\ProductLabelsInsights\Model\RequestContext;
use KramKit\ProductLabelsInsights\Model\Ticket;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Collect implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $responses,
        private readonly RequestContext $context,
        private readonly Config $config,
        private readonly Ticket $tickets,
        private readonly MetricStore $metrics,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Json
    {
        $result = $this->responses->create();
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $store = $this->context->enabledStore();
        if ($store === null || !$this->request->isXmlHttpRequest()) {
            return $result->setHttpResponseCode(403)->setData([]);
        }
        $contentType = strtolower(trim(explode(';', (string)$this->request->getHeader('Content-Type'), 2)[0]));
        if ($contentType !== 'application/json') {
            return $result->setHttpResponseCode(415)->setData([]);
        }
        $content = $this->request->getContent();
        if (!is_string($content) || strlen($content) > 9500) {
            return $result->setHttpResponseCode(413)->setData([]);
        }
        try {
            $events = json_decode($content, true, 6, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $result->setHttpResponseCode(400)->setData([]);
        }
        if (!is_array($events) || !array_is_list($events) || !$events || count($events) > 16) {
            return $result->setHttpResponseCode(400)->setData([]);
        }

        try {
            $now = time();
            $schedule = $this->config->schedule($store);
            foreach ($events as $event) {
                if (!is_array($event) || !is_string($event['ticket'] ?? null)
                    || !in_array($event['type'] ?? null, ['impression', 'open', 'eligible'], true)
                ) {
                    continue;
                }
                $claims = $this->tickets->read($event['ticket'], $store, $now, $schedule);
                if (!$claims) {
                    continue;
                }
                $type = $event['type'];
                if (($type === 'eligible' && $claims['study'] === '')
                    || ($type === 'open' && ($claims['surface'] === 'product' || $claims['study'] !== ''))
                    || ($type === 'impression' && $claims['arm'] === 'control')
                ) {
                    continue;
                }
                $this->metrics->record($claims, $type);
            }
        } catch (Throwable) {
            $this->logger->warning('Product Label Insights could not record storefront counts.');
            return $result->setHttpResponseCode(503)->setData([]);
        }
        return $result->setData([]);
    }
}
