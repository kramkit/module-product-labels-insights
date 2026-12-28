<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

class StudyResult
{
    public const EXPORT_MINIMUM = 5;

    public static function build(Study $study, array $rows, int $now): array
    {
        $arms = array_column($rows, null, 'arm');
        $control = (int)($arms['control']['eligible'] ?? 0);
        $treatment = (int)($arms['treatment']['eligible'] ?? 0);
        $countsVisible = min($control, $treatment) >= self::EXPORT_MINIMUM;
        $visibility = $treatment ? (int)($arms['treatment']['impression'] ?? 0) / $treatment : 0;
        $ratioZ = $control + $treatment > 0 ? abs($control - $treatment) / sqrt($control + $treatment) : 0;
        $oldest = gmdate('Y-m-d', $now - (MetricStore::RETENTION_DAYS - 1) * 86400);
        $status = match (true) {
            $now < $study->start => 'scheduled',
            $now < $study->end => 'running',
            gmdate('Y-m-d', $study->start) < $oldest => 'data_expired',
            min($control, $treatment) < $study->minimumPerArm => 'insufficient_sample',
            $ratioZ >= 3.29 => 'allocation_guardrail_failed',
            $visibility < $study->minimumVisibility => 'visibility_guardrail_failed',
            default => 'complete',
        };
        $rates = [];
        foreach (['control', 'treatment'] as $arm) {
            $eligible = (int)($arms[$arm]['eligible'] ?? 0);
            $cart = (int)($arms[$arm]['cart'] ?? 0);
            $rates[$arm] = [
                'eligible' => $countsVisible ? $eligible : null,
                'cart' => $countsVisible ? $cart : null,
                'cart_rate' => $status === 'complete' ? $cart / $eligible : null,
            ];
        }

        return self::definition($study) + [
            'treatment_visibility' => $countsVisible ? $visibility : null,
            'allocation_z' => $countsVisible ? $ratioZ : null,
            'status' => $status,
            'control' => $rates['control'],
            'treatment' => $rates['treatment'],
            'cart_rate_difference' => $status === 'complete'
                ? $rates['treatment']['cart_rate'] - $rates['control']['cart_rate'] : null,
        ];
    }

    /** Newcombe interval for two independent proportions using Wilson score limits. */
    public static function interval(array $result): ?array
    {
        if (($result['status'] ?? null) !== 'complete' || !isset($result['cart_rate_difference'])) {
            return null;
        }
        $bound = static function (array $arm): array {
            $p = $arm['cart_rate'];
            $n = $arm['eligible'];
            $z = 1.96;
            $d = 1 + $z * $z / $n;
            $center = ($p + $z * $z / (2 * $n)) / $d;
            $margin = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $d;
            return [$center - $margin, $center + $margin];
        };
        $control = $result['control'];
        $treatment = $result['treatment'];
        [$cl, $cu] = $bound($control);
        [$tl, $tu] = $bound($treatment);
        $diff = $result['cart_rate_difference'];
        return [
            $diff - hypot($treatment['cart_rate'] - $tl, $cu - $control['cart_rate']),
            $diff + hypot($tu - $treatment['cart_rate'], $control['cart_rate'] - $cl),
        ];
    }

    public static function definition(Study $study): array
    {
        return [
            'id' => $study->id,
            'definition' => $study->digest(),
            'family' => $study->family,
            'surface' => 'product',
            'starts_utc' => gmdate(DATE_ATOM, $study->start),
            'ends_utc' => gmdate(DATE_ATOM, $study->end),
            'minimum_per_arm' => $study->minimumPerArm,
            'minimum_treatment_visibility' => $study->minimumVisibility,
        ];
    }
}
