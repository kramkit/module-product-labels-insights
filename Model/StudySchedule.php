<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use JsonException;

class StudySchedule
{
    private const MAX_STUDIES = 12;
    private const MAX_BYTES = 48000;

    private function __construct(
        private readonly array $studies,
        public readonly bool $legacy = false
    ) {
    }

    public static function parse(string $value, int $store): ?self
    {
        if ($store < 1 || strlen($value) > self::MAX_BYTES) {
            return null;
        }
        if (trim($value) === '') {
            return new self([]);
        }

        try {
            $settings = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $legacy = Study::fromSettings($settings);
        if ($legacy !== null) {
            return new self([$legacy->id => $legacy], true);
        }
        if (!is_array($settings) || count($settings) !== 2 || ($settings['store_id'] ?? null) !== $store
            || !is_array($settings['studies'] ?? null) || !array_is_list($settings['studies'])
            || count($settings['studies']) > self::MAX_STUDIES
        ) {
            return null;
        }

        $studies = [];
        foreach ($settings['studies'] as $definition) {
            $study = Study::fromSettings($definition);
            if ($study === null || isset($studies[$study->id])) {
                return null;
            }
            foreach ($studies as $existing) {
                if ($study->start < $existing->end && $existing->start < $study->end
                    && array_intersect($study->products, $existing->products)
                ) {
                    return null;
                }
            }
            $studies[$study->id] = $study;
        }
        uasort($studies, static fn (Study $a, Study $b): int => [$a->start, $a->id] <=> [$b->start, $b->id]);
        return new self($studies);
    }

    /** @return list<Study> */
    public function list(): array
    {
        return array_values($this->studies);
    }

    public function get(string $id): ?Study
    {
        return $this->studies[$id] ?? null;
    }

    public function eligible(string $surface, int $product, string $family, string $position, int $now): ?Study
    {
        foreach ($this->studies as $study) {
            if ($study->matches($surface, $product, $family, $position, $now)) {
                return $study;
            }
        }
        return null;
    }
}
