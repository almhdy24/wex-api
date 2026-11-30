<?php

namespace App\Services;

use App\Models\ExchangeRateModel;
use App\Models\SettingModel;
use Config\Wex;

/**
 * PricingService
 *
 * The single source of truth for all pricing, currency conversion,
 * discount, and rounding calculations across the platform.
 * All monetary calculations use strict integer arithmetic.
 */
class PricingService
{
    protected SettingModel $settingModel;
    protected ExchangeRateModel $rateModel;

    protected ?PriceService $price = null;
    protected ?int $cachedRate = null;
    protected ?string $cachedRateUpdatedAt = null;
    protected ?int $cachedRoundingStep = null;
    protected ?int $cachedAppDiscountPercent = null;

    public function __construct(
        ?SettingModel $settingModel = null,
        ?ExchangeRateModel $rateModel = null,
        ?PriceService $price = null
    ) {
        $this->price        = $price ?? new PriceService($settingModel);
        $this->settingModel = $settingModel ?? new SettingModel();
        $this->rateModel    = $rateModel ?? new ExchangeRateModel();
    }

    /**
     * Retrieves current exchange rate in whole SDG per 1 AED.
     */
    public function getCurrentRateSdg(): int
    {
        if ($this->cachedRate !== null) {
            return $this->cachedRate;
        }

        $this->cachedRate = $this->price()->rate();

        return $this->cachedRate;
    }

    /**
     * Retrieves the UTC timestamp when the current exchange rate was last updated.
     */
    public function getRateUpdatedAt(): string
    {
        if ($this->cachedRateUpdatedAt !== null) {
            return $this->cachedRateUpdatedAt;
        }

        $row = $this->settingModel->where('key', 'exchange_rate_sdg')->first();
        if ($row && !empty($row->updated_at)) {
            $this->cachedRateUpdatedAt = gmdate('Y-m-d\TH:i:s\Z', strtotime($row->updated_at));
        } else {
            $this->cachedRateUpdatedAt = gmdate('Y-m-d\TH:i:s\Z');
        }

        return $this->cachedRateUpdatedAt;
    }

    /**
     * Retrieves the UTC timestamp when prices or rates were last updated.
     */
    public function getPricesUpdatedAt(): string
    {
        $row = $this->settingModel->where('key', 'prices_updated_at')->first();
        if ($row && !empty($row->value)) {
            $ts = strtotime($row->value);
            return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : gmdate('Y-m-d\TH:i:s\Z');
        }

        return $this->getRateUpdatedAt();
    }

    /**
     * Retrieves the rounding step in whole SDG (setting price_rounding_step, default 5000).
     */
    public function getRoundingStepSdg(): int
    {
        if ($this->cachedRoundingStep !== null) {
            return $this->cachedRoundingStep;
        }

        $this->cachedRoundingStep = $this->price()->step();

        return $this->cachedRoundingStep;
    }

    /**
     * Retrieves the platform app discount percentage (default 3%).
     */
    public function getAppDiscountPercent(): int
    {
        if ($this->cachedAppDiscountPercent !== null) {
            return $this->cachedAppDiscountPercent;
        }

        $row = $this->settingModel->where('key', 'app_discount_percent')->first();
        $this->cachedAppDiscountPercent = $row ? max(0, min(100, (int) $row->value)) : (new Wex())->defaultAppDiscountPercent;

        return $this->cachedAppDiscountPercent;
    }

    /**
     * Converts a reference price to whole SDG. Thin wrapper over PriceService::finalSdg (the one price path).
     */
    public function convertAedToSdg(int $priceAed, ?int $rateSdg = null, ?int $roundingStep = null): int
    {
        return $this->price()->finalSdg($priceAed, $rateSdg ?? $this->getCurrentRateSdg(), $roundingStep ?? $this->getRoundingStepSdg());
    }

    /**
     * Rounds an SDG amount to the NEAREST configured step (half rounds up), same rule as PriceService::round.
     */
    public function roundSdg(int $amountSdg, ?int $step = null): int
    {
        return PriceService::round($amountSdg, $step ?? $this->getRoundingStepSdg());
    }

    public function price(): PriceService
    {
        // lazy: callers that skip the constructor (plain-PHP characterization tests) still get a working service
        return $this->price ??= new PriceService($this->settingModel ?? null);
    }

    /**
     * Calculates item prices in AED and SDG with rounding step applied.
     *
     * @return array{unit_price_aed: int, line_total_aed: int, unit_price_sdg: int, line_total_sdg: int, quantity: int}
     */
    public function calculateOrderItemPrices(int $priceAed, int $rateSdg, int $quantity, ?int $roundingStep = null): array
    {
        $step = $roundingStep ?? $this->getRoundingStepSdg();
        $unitPriceSdg = $this->convertAedToSdg($priceAed, $rateSdg, $step);
        $lineTotalSdg = $unitPriceSdg * $quantity;
        $lineTotalAed = $priceAed * $quantity;

        return [
            'unit_price_aed' => $priceAed,
            'line_total_aed' => $lineTotalAed,
            'unit_price_sdg' => $unitPriceSdg,
            'line_total_sdg' => $lineTotalSdg,
            'quantity'       => $quantity,
        ];
    }

    /**
     * Computes the order price breakdown:
     * - subtotal_aed
     * - subtotal_sdg (converted at snapshot rate or sum of line totals)
     * - discount_sdg (computed percentage from subtotal_sdg, rounded)
     * - delivery_fee_sdg (added as-is)
     * - total_sdg (rounded final total)
     *
     * @param int $subtotalAed Sum of item line totals in AED
     * @param int $rateSdg Snapshot exchange rate
     * @param int $discountPercent Snapshot discount percentage
     * @param int $deliveryFeeSdg Delivery fee in whole SDG
     * @param int|null $roundingStep Rounding step in whole SDG
     * @param int|null $subtotalSdg Sum of item line totals in SDG (if already computed)
     * @return array{subtotal_aed: int, subtotal_sdg: int, discount_sdg: int, delivery_fee_sdg: int, total_sdg: int}
     */
    public function calculateOrderTotals(
        int $subtotalAed,
        int $rateSdg,
        int $discountPercent,
        int $deliveryFeeSdg,
        ?int $roundingStep = null,
        ?int $subtotalSdg = null,
        int $couponDiscountSdg = 0
    ): array {
        $step = $roundingStep ?? $this->getRoundingStepSdg();

        // 1. Subtotal in SDG (sum of line totals if provided, otherwise computed from subtotalAed)
        if ($subtotalSdg === null) {
            $rawSubtotalSdg = $subtotalAed * $rateSdg;
            $subtotalSdg    = $this->roundSdg($rawSubtotalSdg, $step);
        }

        // 2. App discount: the amount AFTER the discount is rounded to the price grid and the discount is the
        //    difference, so subtotal - discount stays on the grid and the breakdown always adds up exactly.
        $discountSdg = 0;
        if ($discountPercent > 0 && $subtotalSdg > 0) {
            $after       = min($subtotalSdg, PriceService::roundGrid(intdiv($subtotalSdg * (100 - min(100, $discountPercent)), 100), $step));
            $discountSdg = $subtotalSdg - $after;
        }

        // 3. Subtotal after discount
        $afterDiscount = max(0, $subtotalSdg - $discountSdg);

        // 3b. Coupon (already computed from this same $afterDiscount by CouponService, on the grid; never exceeds it)
        $couponDiscountSdg = max(0, min($couponDiscountSdg, $afterDiscount));
        $afterDiscount    -= $couponDiscountSdg;

        // 4. Grand total = what the breakdown shows. No further rounding: every part is on the grid except an
        //    admin-set delivery fee, which is added as entered.
        $totalSdg = $afterDiscount + max(0, $deliveryFeeSdg);

        return [
            'subtotal_aed'     => $subtotalAed,
            'subtotal_sdg'     => $subtotalSdg,
            'discount_sdg'     => $discountSdg,
            'coupon_discount_sdg' => $couponDiscountSdg,
            'delivery_fee_sdg' => max(0, $deliveryFeeSdg),
            'total_sdg'        => $totalSdg,
        ];
    }
}
