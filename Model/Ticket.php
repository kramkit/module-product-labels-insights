<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use JsonException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Config\ConfigOptionsListConstants;

class Ticket
{
    public const LIFETIME = 900;
    public const MAX_LENGTH = 512;
    public const SURFACES = ['list', 'product', 'widget', 'related', 'upsell', 'crosssell', 'wishlist', 'compare'];

    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    public function available(): bool
    {
        return $this->secret() !== '';
    }

    public function issue(
        string $visit,
        int $store,
        string $surface,
        string $family,
        int $product,
        int $now,
        ?Study $study
    ): array {
        $definition = $study ? $study->digest() : '';
        $day = gmdate('Y-m-d', $now);
        $unit = implode('/', [$visit, $store, $surface, $family, $definition ?: $day]);
        $arm = $study ? $this->arm($visit, $store, $definition) : 'observed';
        $claims = [
            $this->mac('deduplication', $unit),
            $day,
            $store,
            $surface,
            $family,
            $definition,
            $arm,
            $product,
            min($now + self::LIFETIME, $study?->end ?? PHP_INT_MAX),
        ];
        $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return [
            'family' => $family,
            'arm' => $arm,
            'study' => $definition,
            'ticket' => $payload . '.' . $this->mac('placement', $payload),
        ];
    }

    public function read(string $ticket, int $store, int $now, ?StudySchedule $schedule): ?array
    {
        if (strlen($ticket) > self::MAX_LENGTH || !$this->available()
            || !preg_match('/\A([a-zA-Z0-9_-]+)\.([0-9a-f]{64})\z/D', $ticket, $parts)
            || !hash_equals($this->mac('placement', $parts[1]), $parts[2])
        ) {
            return null;
        }

        try {
            [$key, $day, $scope, $surface, $family, $definition, $arm, $product, $expires] = json_decode(
                base64_decode(strtr($parts[1], '-_', '+/')),
                true,
                4,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            return null;
        }
        if ($scope !== $store || $expires <= $now || $expires > $now + self::LIFETIME) {
            return null;
        }
        if ($definition !== '') {
            $study = $schedule?->eligible($surface, $product, $family, 'name', $now);
            if ($study === null || $study->digest() !== $definition) {
                return null;
            }
        }
        return [
            'entry_key' => $key,
            'first_day' => $day,
            'store_id' => $scope,
            'surface' => $surface,
            'family' => $family,
            'study' => $definition,
            'arm' => $arm,
            'product' => $product,
        ];
    }

    private function arm(string $visit, int $store, string $definition): string
    {
        $allocation = $this->mac('allocation', implode('/', [$visit, $store, $definition]));
        return hexdec($allocation[0]) < 8 ? 'control' : 'treatment';
    }

    private function mac(string $purpose, string $data): string
    {
        return hash_hmac('sha256', "kramkit-product-label-insights/v1/{$purpose}/{$data}", $this->secret());
    }

    private function secret(): string
    {
        return trim((string)$this->deployment->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY));
    }
}
