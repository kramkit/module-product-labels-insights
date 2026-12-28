<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Console;

use KramKit\ProductLabelsInsights\Model\Config;
use KramKit\ProductLabelsInsights\Model\MetricStore;
use KramKit\ProductLabelsInsights\Model\Study;
use KramKit\ProductLabelsInsights\Model\StudyResult;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Report extends Command
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly MetricStore $metrics
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:product-labels:insights')
            ->setDescription('Export local product label associations or evaluate a scheduled holdout study.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID or code')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'UTC days including today', '14')
            ->addOption('studies', null, InputOption::VALUE_NONE, 'List holdout studies for this store')
            ->addOption('study', null, InputOption::VALUE_OPTIONAL, 'Return the holdout study with this ID', false)
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'json or csv', 'json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeCode = (string)$input->getOption('store');
        $days = (string)$input->getOption('days');
        $format = $input->getOption('format');
        $studyId = $input->getOption('study');
        $listing = $input->getOption('studies');
        $studyReport = $studyId !== false;
        if ($storeCode === '' || !ctype_digit($days) || (int)$days < 1 || (int)$days > MetricStore::RETENTION_DAYS
            || !in_array($format, ['json', 'csv'], true) || (($listing || $studyReport) && $format !== 'json')
            || ($listing && $studyReport)
        ) {
            $output->writeln('Choose a storefront store view and 1 to 45 days. Use either study option with JSON.');
            return self::INVALID;
        }
        try {
            $store = (int)$this->stores->getStore($storeCode)->getId();
        } catch (NoSuchEntityException) {
            $store = 0;
        }
        if (!$store) {
            $output->writeln('Choose an existing storefront store view.');
            return self::INVALID;
        }

        $now = time();
        $since = gmdate('Y-m-d', $now - ((int)$days - 1) * 86400);
        if ($listing || $studyReport) {
            $schedule = $this->config->schedule($store);
            if ($schedule === null) {
                $output->writeln('Set a valid and unambiguous study schedule for this store view.');
                return self::INVALID;
            }
            $studies = $schedule->list();
            if ($listing) {
                $this->writeJson($output, [
                    'store_id' => $store,
                    'studies' => array_map(static fn (Study $study): array => StudyResult::definition($study) + [
                        'window' => $now < $study->start ? 'scheduled' : ($now < $study->end ? 'running' : 'ended'),
                    ], $studies),
                ]);
                return self::SUCCESS;
            }
            $definition = $studyId === null && count($studies) === 1
                ? $studies[0]
                : $schedule->get((string)$studyId);
            if (!$definition instanceof Study) {
                $output->writeln('Choose a configured study with --study=ID. Use --studies to see available IDs.');
                return self::INVALID;
            }
            $rows = $this->metrics->totals($store, $definition->digest(), gmdate('Y-m-d', $definition->start));
            $this->writeJson($output, ['store_id' => $store] + StudyResult::build($definition, $rows, $now));
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($this->metrics->totals($store, '', $since) as $row) {
            if ((int)$row['impression'] < StudyResult::EXPORT_MINIMUM) {
                continue;
            }
            $impressions = (int)$row['impression'];
            $rows[] = [
                'store_id' => $store, 'since_utc' => $since, 'surface' => $row['surface'],
                'family' => $row['family'], 'impressions' => $impressions, 'product_opens' => (int)$row['open'],
                'cart_additions' => (int)$row['cart'],
            ];
        }
        if ($format === 'json') {
            $this->writeJson($output, ['type' => 'observational', 'store_id' => $store, 'since_utc' => $since, 'rows' => $rows]);
        } else {
            $stream = fopen('php://memory', 'w+');
            fputcsv($stream, [
                'store_id', 'since_utc', 'surface', 'family', 'impressions', 'product_opens', 'cart_additions',
            ], ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($stream, $row, ',', '"', '');
            }
            rewind($stream);
            $output->write(stream_get_contents($stream), false, OutputInterface::OUTPUT_RAW);
            fclose($stream);
        }
        return self::SUCCESS;
    }

    private function writeJson(OutputInterface $output, array $report): void
    {
        $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
