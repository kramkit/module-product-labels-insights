<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;

class Study
{
    public const MAX_DURATION = 28 * 86400;

    private function __construct(
        public readonly string $id,
        public readonly string $family,
        public readonly array $products,
        public readonly int $start,
        public readonly int $end,
        public readonly int $minimumPerArm,
        public readonly float $minimumVisibility
    ) {
    }

    public static function parse(string $definition): ?self
    {
        if (strlen($definition) > 4096) {
            return null;
        }
        try {
            return self::fromSettings(json_decode($definition, true, 5, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
    }

    public static function fromSettings(mixed $settings): ?self
    {
        $keys = ['id', 'family', 'products', 'start', 'end', 'minimum_per_arm', 'minimum_visibility'];
        if (!is_array($settings) || count($settings) !== count($keys) || array_diff($keys, array_keys($settings))) {
            return null;
        }
        $start = self::utc($settings['start']);
        $end = self::utc($settings['end']);
        $products = $settings['products'];
        $minimum = $settings['minimum_per_arm'];
        $visibility = $settings['minimum_visibility'];
        if (!is_string($settings['id']) || !preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/D', $settings['id'])
            || !self::validFamily($settings['family'])
            || $start === null || $end === null || $end - $start < 86400 || $end - $start > self::MAX_DURATION
            || !is_array($products) || !array_is_list($products) || !$products || count($products) > 100
            || !is_int($minimum) || $minimum < 100 || $minimum > 1000000
            || !(is_float($visibility) || is_int($visibility)) || $visibility < 0.5 || $visibility > 1
        ) {
            return null;
        }
        foreach ($products as $product) {
            if (!is_int($product) || $product < 1 || $product > 2147483647) {
                return null;
            }
        }
        $products = array_values(array_unique($products));
        sort($products, SORT_NUMERIC);
        return new self($settings['id'], $settings['family'], $products, $start, $end, $minimum, $visibility);
    }

    public static function validFamily(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/D', $value) === 1;
    }

    public function matches(string $surface, int $product, string $family, string $position, int $time): bool
    {
        return $this->isActive($time) && $surface === 'product' && $position === 'name'
            && $family === $this->family && in_array($product, $this->products, true);
    }

    public function isActive(int $time): bool
    {
        return $time >= $this->start && $time < $this->end;
    }

    public function digest(): string
    {
        return hash('sha256', json_encode(get_object_vars($this), JSON_THROW_ON_ERROR));
    }

    private static function utc(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $value)) {
            return null;
        }
        $format = 'Y-m-d\TH:i:s\Z';
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        return $date && $date->format($format) === $value ? $date->getTimestamp() : null;
    }
}
