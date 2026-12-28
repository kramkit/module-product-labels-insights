<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use Magento\Framework\App\ResourceConnection;
use Zend_Db_Expr;

class MetricStore
{
    public const RETENTION_DAYS = 45;

    private const TABLE = 'kramkit_product_label_metrics';
    private const COUNTERS = ['eligible', 'impression', 'open', 'cart'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function record(array $placement, string $event): void
    {
        $arm = $placement['arm'];
        $counters = [
            'eligible' => 1,
            'impression' => (int)($event === 'impression' && $arm !== 'control'
                || $arm === 'observed' && in_array($event, ['open', 'cart'], true)),
            'open' => (int)($event === 'open'),
            'cart' => (int)($event === 'cart'),
        ];
        unset($placement['product']);
        $connection = $this->resource->getConnection();
        $updates = [];
        foreach ($counters as $field => $flag) {
            $updates[$field] = new Zend_Db_Expr('GREATEST(' . $connection->quoteIdentifier($field) . ', ' . $flag . ')');
        }
        $connection->insertOnDuplicate($this->resource->getTableName(self::TABLE), $placement + $counters, $updates);
    }

    public function totals(int $store, string $study, string $since): array
    {
        $connection = $this->resource->getConnection();
        $columns = ['family', 'surface', 'arm'];
        foreach (self::COUNTERS as $field) {
            $columns[$field] = new Zend_Db_Expr('SUM(' . $connection->quoteIdentifier($field) . ')');
        }
        return $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), $columns)
                ->where('store_id = ?', $store)
                ->where('study = ?', $study)
                ->where('first_day >= ?', $since)
                ->group(['family', 'surface', 'arm'])
                ->order(['family', 'surface', 'arm'])
        );
    }

    public function purge(int $now): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['first_day < ?' => gmdate('Y-m-d', $now - (self::RETENTION_DAYS - 1) * 86400)]
        );
    }
}
