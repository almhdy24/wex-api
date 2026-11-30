<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\BannedPhrases;
use App\Services\TrustPointsService;
use App\Validation\Store\TrustPointsRequest;
use CodeIgniter\Test\CIUnitTestCase;

/** Every built-in trust point obeys the same caps and banned-phrase rule as admin input (no exemptions). @internal */
final class TrustPointsDefaultsTest extends CIUnitTestCase
{
    public function testDefaultsSatisfyTheCaps(): void
    {
        $this->assertLessThanOrEqual(TrustPointsRequest::MAX_POINTS, count(TrustPointsService::DEFAULTS));
        foreach (TrustPointsService::DEFAULTS as $p) {
            $this->assertLessThanOrEqual(TrustPointsRequest::MAX_TITLE, mb_strlen($p['title']), $p['title']);
            $this->assertLessThanOrEqual(TrustPointsRequest::MAX_SUB, mb_strlen($p['sub']), $p['sub']);
            $this->assertNull(BannedPhrases::find($p['title'] . ' ' . $p['sub']));
        }
        [$json, $err] = TrustPointsRequest::check(TrustPointsService::DEFAULTS);
        $this->assertNull($err);
        $this->assertNotNull($json);
    }

    public function testRenderedSubsStayWithinTheCap(): void
    {
        foreach ([1, 2, 3, 11, 72] as $h) {
            foreach (TrustPointsService::all(['lock_hours' => $h, 'shop_address' => str_repeat('شارع الستين بالخرطوم ', 5)]) as $p) {
                $this->assertLessThanOrEqual(TrustPointsRequest::MAX_SUB, mb_strlen($p['sub'] ?? ''));
            }
        }
    }
}
