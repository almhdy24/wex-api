<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Enums\AlertType;

/** POST /alerts {product_id, type: back_in_stock|price_drop, target_price?: whole SDG} */
final class AlertCreateRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        $productId = $this->positiveInt($body, 'product_id', 'Store.product_id_invalid');
        $type = AlertType::tryFrom((string) ($body['type'] ?? ''));
        if ($type === null) {
            $this->errors['type'] = lang('Store.alert_type_invalid');
        }
        $target = null;
        $raw = $body['target_price'] ?? null;
        if ($raw !== null && $raw !== '') {
            if ($type === AlertType::BackInStock) {
                $this->errors['target_price'] = lang('Store.alert_target_not_allowed');
            } else {
                $target = $this->positiveInt($body, 'target_price', 'Store.alert_target_invalid');
            }
        }

        return ['product_id' => $productId, 'type' => $type, 'target_price' => $target];
    }
}
