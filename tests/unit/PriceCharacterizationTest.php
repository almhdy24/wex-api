<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PricingService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Round C 5.1: characterization of the price maths. Committed first with the LEGACY numbers (round UP to the step,
 * commit 57c289a); after PriceService::finalSdg became the one path (round to the NEAREST step) the only changed
 * expectations are the ones marked "legacy was" below: that diff is the reviewed behaviour change.
 *
 * @internal
 */
final class PriceCharacterizationTest extends CIUnitTestCase
{
    /** @return array<string,array{int,int,int,int}> */
    public static function cases(): array
    {
        // aed, rate, step, expected sdg
        return [
            'exact multiple'        => [1234, 3000, 100, 3702000],
            'small aed'             => [37, 3000, 100, 111000],
            'half rounds up'        => [1, 650, 100, 700],
            'step 5000 exact'       => [1000, 650, 5000, 650000],
            'step 5000 nearest'     => [1234, 3012, 5000, 3715000],   // legacy was 3720000 (ceil)
            'step 5000 tiny price'  => [1, 650, 5000, 5000],          // never zero: one step
        ];
    }

    /** @dataProvider cases */
    public function testConvert(int $aed, int $rate, int $step, int $expected): void
    {
        $this->assertSame($expected, (new PricingService())->convertAedToSdg($aed, $rate, $step));
    }
}
