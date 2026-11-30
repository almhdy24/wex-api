<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SettingModel;
use Config\Wex;

/**
 * The ONE price path. Every customer-visible SDG amount (list, detail, related/compare/facets, cart quote,
 * order item snapshot, order total, price alerts, admin form) goes through finalSdg() or round():
 *
 *   final SDG = reference price x exchange rate, rounded to the NEAREST price_rounding_step (half rounds up),
 *   served as an integer. A positive price never rounds to zero (it becomes one step).
 *
 * The reference price, the rate and the reference currency are internal: they never appear in a public
 * response (tests/feature/PublicPriceLeakTest.php scans every public endpoint). Integer maths only, no
 * subtraction on unsigned columns.
 */
final class PriceService
{
    public const SETTING_STEP = 'price_rounding_step';
    public const DEFAULT_STEP = 5000;
    public const MIN_STEP     = 1;
    public const MAX_STEP     = 100000;

    private ?int $rate = null;
    private ?int $step = null;

    public function __construct(private ?SettingModel $settings = null)
    {
    }

    /** Lazy: the pure maths (finalSdg/round) must work without the framework or a database. */
    private function settings(): SettingModel
    {
        return $this->settings ??= new SettingModel();
    }

    /** Pure rounding to the nearest step; half rounds up; a positive amount never becomes zero. */
    public static function round(int $amount, int $step): int
    {
        $step    = max(self::MIN_STEP, $step);
        $rounded = self::roundGrid($amount, $step);

        return $amount > 0 && $rounded === 0 ? $step : $rounded;
    }

    /** Nearest step, half up, zero allowed: for discounts, so (subtotal - discount) stays on the price grid. */
    public static function roundGrid(int $amount, int $step): int
    {
        $step = max(self::MIN_STEP, $step);
        if ($amount <= 0) {
            return 0;
        }

        return $step === 1 ? $amount : intdiv(2 * $amount + $step, 2 * $step) * $step;
    }

    /** Final customer price in whole SDG for a reference price (whole units of the reference currency). */
    public function finalSdg(int $referencePrice, ?int $rate = null, ?int $step = null): int
    {
        return self::round(max(0, $referencePrice) * ($rate ?? $this->rate()), $step ?? $this->step());
    }

    /** Current exchange rate: whole SDG per 1 reference unit (internal). */
    public function rate(): int
    {
        return $this->rate ??= $this->readRate();
    }

    /** Current rounding step in SDG: setting price_rounding_step (1..100000, default 5000). */
    public function step(): int
    {
        return $this->step ??= $this->readStep();
    }

    public static function clampStep(int $step): int
    {
        return max(self::MIN_STEP, min(self::MAX_STEP, $step));
    }

    private function readRate(): int
    {
        $row = $this->settings()->where('key', 'exchange_rate_sdg')->first();

        return $row ? (int) $row->value : (new Wex())->defaultExchangeRateSdg;
    }

    private function readStep(): int
    {
        $row = $this->settings()->where('key', self::SETTING_STEP)->first();

        return $row !== null && (int) $row->value >= self::MIN_STEP ? self::clampStep((int) $row->value) : self::DEFAULT_STEP;
    }
}
