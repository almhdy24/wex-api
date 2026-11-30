<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PriceService;
use App\Services\PricingService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Round C 5.1: PriceService::finalSdg is the one price path: reference x rate, rounded to the NEAREST
 * price_rounding_step (half up), integer, never zero for a positive price. PricingService delegates to it.
 *
 * @internal
 */
final class PriceServiceTest extends CIUnitTestCase
{
    public function testNearestStepHalfUp(): void
    {
        $this->assertSame(0, PriceService::round(0, 5000));
        $this->assertSame(5000, PriceService::round(1, 5000), 'a positive price never becomes zero');
        $this->assertSame(5000, PriceService::round(2499, 5000));
        $this->assertSame(5000, PriceService::round(2500, 5000), 'half rounds up');
        $this->assertSame(5000, PriceService::round(7499, 5000));
        $this->assertSame(10000, PriceService::round(7500, 5000));
        $this->assertSame(3715000, PriceService::round(3716808, 5000));
        $this->assertSame(3720000, PriceService::round(3717500, 5000));
        $this->assertSame(1234, PriceService::round(1234, 1), 'step 1 keeps the amount');
        $this->assertSame(7 * 100000, PriceService::round(650000, 100000));
    }

    public function testFinalSdgIsIntegerReferenceTimesRate(): void
    {
        $p = new PriceService();
        $v = $p->finalSdg(1234, 3012, 5000);
        $this->assertIsInt($v);
        $this->assertSame(3715000, $v);
        $this->assertSame(650000, $p->finalSdg(1000, 650, 5000));
        $this->assertSame(0, $p->finalSdg(0, 650, 5000));
        $this->assertSame(0, $p->finalSdg(-5, 650, 5000), 'negative input is clamped, no unsigned subtraction anywhere');
    }

    public function testPricingServiceDelegatesToTheOnePath(): void
    {
        $pricing = new PricingService();
        $price   = new PriceService();
        foreach ([[1, 650, 5000], [37, 3000, 100], [1234, 3012, 5000], [999999, 4321, 25000]] as [$aed, $rate, $step]) {
            $this->assertSame($price->finalSdg($aed, $rate, $step), $pricing->convertAedToSdg($aed, $rate, $step));
        }
    }

    public function testOrderItemAndTotalUseTheSameRounding(): void
    {
        $pricing = new PricingService();
        $item = $pricing->calculateOrderItemPrices(1234, 3012, 2, 5000);
        $this->assertSame(3715000, $item['unit_price_sdg']);
        $this->assertSame(7430000, $item['line_total_sdg']);
        $t = $pricing->calculateOrderTotals(2468, 3012, 3, 5000, 5000, 7430000);
        // after-discount amount rounds to the grid: 7,430,000 x 97% = 7,207,100 -> 7,205,000; discount = the difference
        $this->assertSame(225000, $t['discount_sdg']);
        $this->assertSame(7210000, $t['total_sdg']);
    }

    public function testBreakdownAlwaysAddsUp(): void
    {
        $pricing = new PricingService();
        foreach ([5000, 100, 1, 25000] as $step) {
            foreach ([0, 3, 10, 50] as $pct) {
                foreach ([1, 37, 1234, 99999] as $aed) {
                    $unit = $pricing->convertAedToSdg($aed, 3012, $step);
                    $t = $pricing->calculateOrderTotals($aed, 3012, $pct, 15000, $step, $unit);
                    $this->assertSame($t['subtotal_sdg'] - $t['discount_sdg'] - $t['coupon_discount_sdg'] + $t['delivery_fee_sdg'], $t['total_sdg']);
                    $this->assertGreaterThanOrEqual(0, $t['discount_sdg']);
                    $this->assertSame(0, ($t['subtotal_sdg'] - $t['discount_sdg']) % $step, 'subtotal after discount stays on the grid');
                }
            }
        }
    }

    public function testStepBounds(): void
    {
        $this->assertSame(1, PriceService::clampStep(0));
        $this->assertSame(100000, PriceService::clampStep(10 ** 9));
        $this->assertSame(5000, PriceService::DEFAULT_STEP);
    }
}
