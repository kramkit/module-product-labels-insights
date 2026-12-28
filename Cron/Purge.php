<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Cron;

use KramKit\ProductLabelsInsights\Model\MetricStore;

class Purge
{
    public function __construct(private readonly MetricStore $metrics)
    {
    }

    public function execute(): void
    {
        $this->metrics->purge(time());
    }
}
