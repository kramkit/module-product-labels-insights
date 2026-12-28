<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Plugin;

use KramKit\ProductLabels\Model\Storefront\Batch;
use KramKit\ProductLabelsInsights\Model\Config;
use KramKit\ProductLabelsInsights\Model\RequestContext;
use KramKit\ProductLabelsInsights\Model\Study;
use KramKit\ProductLabelsInsights\Model\Ticket;
use Psr\Log\LoggerInterface;
use Throwable;

class BatchMetadata
{
    public function __construct(
        private readonly RequestContext $context,
        private readonly Config $config,
        private readonly Ticket $tickets,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterResolve(Batch $subject, array $result): array
    {
        try {
            $visit = $this->context->visit();
            if (!$visit || empty($result['rows']) || !$this->tickets->available()) {
                return $result;
            }
            $store = $this->context->enabledStore();
            if ($store === null) {
                return $result;
            }
            $schedule = $visit['study'] ? $this->config->schedule($store) : null;
            $now = (int)$result['time'];
            $rows = $result['rows'];
            foreach ($rows as &$row) {
                $surface = $row['surface'];
                $product = $row['product'] ?? 0;
                if (!$product || !in_array($surface, Ticket::SURFACES, true)) {
                    continue;
                }
                foreach ($row['labels'] as $label) {
                    $family = $label['family'] ?? null;
                    if (!Study::validFamily($family) || ($label['end'] && $label['end'] <= $now)) {
                        continue;
                    }
                    $test = $schedule?->eligible($surface, $product, $family, $label['position'], $now);
                    $metadata = $this->tickets->issue($visit['id'], $store, $surface, $family, $product, $now, $test);
                    if ($test !== null) {
                        $metadata['startedAgo'] = $now - $test->start;
                    }
                    $metadata['validFor'] = min(
                        $label['end'] ?: PHP_INT_MAX,
                        $test?->end ?? PHP_INT_MAX
                    ) - $now;
                    $row['insights'][] = $metadata;
                    $row['insightsTag'] = substr($visit['id'], 0, 12);
                }
            }
            unset($row);
            $result['rows'] = $rows;
        } catch (Throwable) {
            $this->logger->warning('Product Label Insights could not prepare storefront measurement.');
        }
        return $result;
    }
}
