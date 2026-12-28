<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/** Serializes store overrides and rejects stale edits. */
class AdminStudies
{
    private const PATH = 'kramkit_productlabels/insights/study';

    public function __construct(private readonly ResourceConnection $resource, private readonly TypeListInterface $cache) {}

    public function save(int $store, string $expected, array $input, string $remove = ''): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');
        $db->beginTransaction();
        try {
            $row = $db->fetchRow($db->select()->from($table, ['config_id', 'value'])
                ->where('scope = ?', 'stores')->where('scope_id = ?', $store)->where('path = ?', self::PATH)->forUpdate(true));
            $raw = $row ? (string)$row['value'] : '';
            if (!hash_equals(hash('sha256', $raw), $expected)) {
                throw new LocalizedException(__('The schedule changed. Reload this page before making changes.'));
            }
            $schedule = StudySchedule::parse($raw, $store);
            if ($schedule === null) {
                throw new LocalizedException(__('The store schedule is invalid. Correct it in configuration before using this page.'));
            }
            $definitions = [];
            $found = false;
            foreach ($schedule->list() as $study) {
                if ($remove !== '' && $study->id === $remove) {
                    if ($study->start <= time()) {
                        throw new LocalizedException(__('Only studies that have not started can be removed.'));
                    }
                    $found = true;
                    continue;
                }
                $definitions[] = self::settings($study);
            }
            if ($remove !== '') {
                if (!$found) {
                    throw new LocalizedException(__('The study was not found. Reload this page.'));
                }
            } else {
                $study = self::fromForm($input);
                if ($study === null || $study->start <= time()) {
                    throw new LocalizedException(__('Check the study fields. The start must be in the future, duration 1–28 days, sample at least 100 per arm, and visibility 50–100%.'));
                }
                $catalog = $this->resource->getTableName('catalog_product_website');
                $stores = $this->resource->getTableName('store');
                $count = $db->fetchOne($db->select()->from(['p' => $catalog], ['COUNT(*)'])
                    ->joinInner(['s' => $stores], 's.website_id = p.website_id', [])
                    ->where('s.store_id = ?', $store)->where('p.product_id IN (?)', $study->products));
                if ((int)$count !== count($study->products)) {
                    throw new LocalizedException(__('Choose only products assigned to this website.'));
                }
                $definitions[] = self::settings($study);
            }
            $value = json_encode(['store_id' => $store, 'studies' => $definitions], JSON_THROW_ON_ERROR);
            if (StudySchedule::parse($value, $store) === null) {
                throw new LocalizedException(__('The schedule must have at most 12 unique study IDs, with no overlapping studies on the same product.'));
            }
            if ($row) {
                $db->update($table, ['value' => $value], ['config_id = ?' => $row['config_id']]);
            } else {
                $db->insert($table, ['scope' => 'stores', 'scope_id' => $store, 'path' => self::PATH, 'value' => $value]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        $this->cache->cleanType('config');
    }

    public function raw(int $store): string
    {
        $db = $this->resource->getConnection();
        return (string)$db->fetchOne($db->select()->from($this->resource->getTableName('core_config_data'), 'value')
            ->where('scope = ?', 'stores')->where('scope_id = ?', $store)->where('path = ?', self::PATH));
    }

    public static function fromForm(array $input): ?Study
    {
        foreach (['id', 'family', 'products', 'start', 'end', 'minimum_per_arm', 'visibility'] as $key) {
            if (!isset($input[$key]) || !is_string($input[$key])) { return null; }
        }
        $products = preg_split('/\s*,\s*/', trim($input['products']));
        if (!$products || array_filter($products, static fn ($id) => !ctype_digit($id) || strlen($id) > 10)
            || !ctype_digit($input['minimum_per_arm']) || !is_numeric($input['visibility'])) { return null; }
        return Study::fromSettings([
            'id' => trim($input['id']), 'family' => trim($input['family']),
            'products' => array_map('intval', $products),
            'start' => str_replace(' ', 'T', trim($input['start'])) . ':00Z',
            'end' => str_replace(' ', 'T', trim($input['end'])) . ':00Z',
            'minimum_per_arm' => (int)$input['minimum_per_arm'],
            'minimum_visibility' => (float)$input['visibility'] / 100,
        ]);
    }

    private static function settings(Study $study): array
    {
        return ['id' => $study->id, 'family' => $study->family, 'products' => $study->products,
            'start' => gmdate('Y-m-d\TH:i:s\Z', $study->start), 'end' => gmdate('Y-m-d\TH:i:s\Z', $study->end),
            'minimum_per_arm' => $study->minimumPerArm, 'minimum_visibility' => $study->minimumVisibility];
    }
}
