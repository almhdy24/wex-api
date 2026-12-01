<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\BannedPhrases;
use App\Services\TrustPointsService;
use App\Validation\Store\TrustPointsRequest;
use CodeIgniter\Test\CIUnitTestCase;

/** Built-in trust points: sub cap and banned-phrase rule as admin input; titles are exempt from the 18 cap only because they are the shipped defaults. @internal */
final class TrustPointsDefaultsTest extends CIUnitTestCase
{
    public function testDefaultsSatisfyTheCaps(): void
    {
        $this->assertLessThanOrEqual(TrustPointsRequest::MAX_POINTS, count(TrustPointsService::DEFAULTS));
        foreach (TrustPointsService::DEFAULTS as $p) {
            $this->assertContains($p['title'], TrustPointsService::defaultTitles());
            $this->assertContains($p['target'], TrustPointsService::TARGETS);
            $this->assertStringNotContainsString('بالجنيه', $p['title']);
            $this->assertLessThanOrEqual(TrustPointsRequest::MAX_SUB, mb_strlen((string) $p['sub']), $p['sub']);
            $this->assertNull(BannedPhrases::find($p['title'] . ' ' . $p['sub']));
        }
        [$json, $err] = TrustPointsRequest::check(TrustPointsService::DEFAULTS);
        $this->assertNull($err);
        $this->assertNotNull($json);
    }

    public function testTheExemptionIsOnlyForTheShippedTitles(): void
    {
        $long = ['icon' => 'x', 'title' => 'عنوان جديد أطول من ثمانية عشر', 'sub' => '', 'active' => true];
        [, $err] = TrustPointsRequest::check([$long]);
        $this->assertNotNull($err);
        [, $err] = TrustPointsRequest::check([['icon' => 'x', 'title' => 'عاين الجهاز عند الاستلام', 'sub' => '', 'active' => true]]);
        $this->assertNull($err);
        [, $err] = TrustPointsRequest::check([['icon' => 'x', 'title' => 'ابدأ', 'sub' => '', 'target' => 'nowhere', 'active' => true]]);
        $this->assertNotNull($err, 'unknown target');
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
