<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PricingService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Round C 5.1: characterization of the price maths BEFORE the single price path (PriceService::finalSdg)
 * replaced round-up with round-to-nearest. These numbers describe the legacy behaviour (ceil to step);
 * the rewritten expectations live in PriceServiceTest. Kept so the change is a visible, reviewed diff.
 *
 * @internal
 */
final class PriceCharacterizationTest extends CIUnitTestCase
{
    /** @return array<string,array{int,int,int,int}> */
    public static function legacyCases(): array
    {
        // aed, rate, step, expected legacy sdg (ceil)
        return [
            'exact multiple'        => [1234, 3000, 100, 3702000],
            'small aed'             => [37, 3000, 100, 111000],
            'ceil at step 100'      => [1, 650, 100, 700],
            'step 5000 exact'       => [1000, 650, 5000, 650000],
            'step 5000 rounds up'   => [1234, 3012, 5000, 3720000],
            'step 5000 tiny price'  => [1, 650, 5000, 5000],
        ];
    }

    /** @dataProvider legacyCases */
    public function testLegacyConvert(int $aed, int $rate, int $step, int $expected): void
    {
        $this->assertSame($expected, (new PricingService())->convertAedToSdg($aed, $rate, $step));
    }
}
