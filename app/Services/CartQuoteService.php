<?php

namespace App\Services;

use App\Exceptions\ValidationFailedException;
use App\Models\ProductModel;
use App\Models\ShippingZoneModel;

/**
 * Server-authoritative cart quote. Uses exactly the pricing path of order creation
 * (rate snapshot, rounding step, floored discount, rounded total), so the amount the app shows
 * before checkout is the amount the order will carry.
 */
class CartQuoteService
{
    public function __construct(
        protected ?PricingService $pricing = null,
        protected ?ProductModel $products = null,
        protected ?ShippingZoneModel $zones = null
    ) {
        $this->pricing  ??= new PricingService();
        $this->products ??= new ProductModel();
        $this->zones    ??= new ShippingZoneModel();
    }

    /**
     * @param array<int,array{product_id:int,quantity:int}> $items
     * @return array<string,mixed>
     */
    public function quote(array $items, string $deliveryType = 'pickup', ?int $zoneId = null, ?string $couponCode = null, ?int $userId = null): array
    {
        $consolidated = [];
        foreach ($items as $i) {
            $pid = (int) ($i['product_id'] ?? 0);
            $qty = (int) ($i['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0 || $qty > 99) {
                throw new ValidationFailedException(['items' => 'الكمية غير صالحة.']);
            }
            $consolidated[$pid] = ($consolidated[$pid] ?? 0) + $qty;
        }
        if ($consolidated === []) {
            throw new ValidationFailedException(['items' => 'السلة فارغة.']);
        }
        if (count($consolidated) > 30) {
            throw new ValidationFailedException(['items' => 'عدد المنتجات في السلة أكبر من المسموح.']);
        }

        $fee = 0;
        if ($deliveryType === 'delivery' && $zoneId) {
            $zone = $this->zones->find($zoneId);
            $fee  = $zone && !empty($zone->is_active) ? (int) $zone->fee_sdg : 0;
        }

        $rate  = $this->pricing->getCurrentRateSdg();
        $step  = $this->pricing->getRoundingStepSdg();
        $pct   = $this->pricing->getAppDiscountPercent();
        $lines = [];
        $subAed = 0;
        $subSdg = 0;
        foreach ($consolidated as $pid => $qty) {
            $p = $this->products->find($pid);
            $available = $p && $p->is_active && (int) $p->stock_quantity >= $qty;
            if (!$p) {
                $lines[] = ['product_id' => $pid, 'quantity' => $qty, 'available' => false, 'unit_price_sdg' => 0, 'line_total_sdg' => 0];
                continue;
            }
            $pr = $this->pricing->calculateOrderItemPrices((int) $p->price_aed, $rate, $qty, $step);
            $subAed += $pr['line_total_aed'];
            $subSdg += $pr['line_total_sdg'];
            $lines[] = [
                'product_id'     => $pid,
                'quantity'       => $qty,
                'available'      => $available,
                'unit_price_sdg' => $pr['unit_price_sdg'],
                'line_total_sdg' => $pr['line_total_sdg'],
            ];
        }
        $t = $this->pricing->calculateOrderTotals($subAed, $rate, $pct, $fee, $step, $subSdg);

        $coupon = null;
        if ($couponCode !== null && trim($couponCode) !== '') {
            $coupon = (new CouponService())->preview($couponCode, $userId, $t['subtotal_sdg'], $t['subtotal_sdg'] - $t['discount_sdg']);
            if ($coupon['valid']) {
                $t = $this->pricing->calculateOrderTotals($subAed, $rate, $pct, $fee, $step, $subSdg, $coupon['discount_sdg']);
            }
        }

        return [
            'items'            => $lines,
            'subtotal_sdg'     => $t['subtotal_sdg'],
            'discount_percent' => $pct,
            'discount_sdg'     => $t['discount_sdg'],
            'coupon'           => $coupon,
            'coupon_discount_sdg' => $t['coupon_discount_sdg'],
            'delivery_fee_sdg' => $t['delivery_fee_sdg'],
            'total_sdg'        => $t['total_sdg'],
        ];
    }
}
