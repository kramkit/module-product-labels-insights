<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Model;

use Magento\Framework\App\Request\Http;

class CartAttribution
{
    public const PARAMETER = 'kramkit_labels_attribution';

    private array $pending = [];

    public function begin(Http $request): void
    {
        $post = $request->getPostValue();
        $value = $post[self::PARAMETER] ?? null;
        if (array_key_exists(self::PARAMETER, $post)) {
            // Remove the ticket before Magento creates or serializes the quote buy request.
            unset($post[self::PARAMETER]);
            $request->setPostValue($post);
        }
        if ($request->getParam(self::PARAMETER) !== null) {
            $request->getQuery()->offsetUnset(self::PARAMETER);
            $request->setParam(self::PARAMETER, null);
        }
        $this->pending = is_string($value) && strlen($value) <= 4 * (Ticket::MAX_LENGTH + 1)
            ? array_slice(explode(',', $value), 0, 4)
            : [];
    }

    public function take(): array
    {
        $pending = $this->pending;
        $this->pending = [];
        return $pending;
    }
}
