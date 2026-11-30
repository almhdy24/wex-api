<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Services\CouponService;

/** POST /coupons/validate {code, items:[{product_id,quantity}], order_type?, shipping_zone_id?} */
final class CouponValidateRequest extends StoreRequest
{
    protected function rules(array $b, bool $partial): array
    {
        $code = CouponService::normalize((string) ($b['code'] ?? ''));
        if ($code === null) {
            $this->errors['code'] = lang('Store.coupon_invalid');
        }
        $items = $b['items'] ?? null;
        if (!is_array($items) || $items === []) {
            $this->errors['items'] = lang('Store.coupon_items_required');
            $items = [];
        }
        $type = (string) ($b['order_type'] ?? 'pickup');
        if (!in_array($type, ['pickup', 'delivery'], true)) {
            $this->errors['order_type'] = lang('Store.order_type_invalid');
        }

        return [
            'code' => $code, 'items' => $items, 'order_type' => $type,
            'shipping_zone_id' => isset($b['shipping_zone_id']) && is_numeric($b['shipping_zone_id']) ? (int) $b['shipping_zone_id'] : null,
        ];
    }
}
