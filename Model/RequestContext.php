<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use Magento\Framework\App\Request\Http;
use Magento\Store\Model\StoreManagerInterface;

class RequestContext
{
    public const VISIT_HEADER = 'X-KramKit-Labels-Visit';

    public function __construct(
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config
    ) {
    }

    public function enabledStore(): ?int
    {
        if (!$this->request->isPost()) {
            return null;
        }
        $store = $this->stores->getStore();
        $id = (int)$store->getId();
        if (!$this->config->enabled($id)) {
            return null;
        }

        // Browser POSTs supply Origin. Use the configured store URL for the comparison.
        $base = parse_url($store->getBaseUrl());
        $scheme = strtolower($base['scheme'] ?? '');
        $host = strtolower($base['host'] ?? '');
        if (!in_array($scheme, ['https', 'http'], true) || $host === '') {
            return null;
        }
        $port = $base['port'] ?? null;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $origin = $scheme . '://' . $host . ($port && $port !== $defaultPort ? ':' . $port : '');
        return $this->request->getHeader('Origin') === $origin ? $id : null;
    }

    public function visit(): ?array
    {
        $value = $this->request->getHeader(self::VISIT_HEADER);
        if (!is_string($value) || !preg_match('/\A([0-9a-f]{32})\.(observe|study|study-v2)\z/D', $value, $matches)
            || !$this->request->isXmlHttpRequest()
        ) {
            return null;
        }
        // A cached beta script can measure, but cannot enforce the schedule boundaries.
        return ['id' => $matches[1], 'study' => $matches[2] === 'study-v2'];
    }
}
