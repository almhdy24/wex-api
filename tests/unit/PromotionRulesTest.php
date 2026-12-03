<?php

namespace Tests\Unit;

use App\Libraries\PromotionRules as R;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class PromotionRulesTest extends CIUnitTestCase
{
    public function testScheduleFilter(): void
    {
        $now = '2026-11-28 12:00:00';
        $base = ['is_active' => 1, 'starts_at' => null, 'ends_at' => null];
        $this->assertTrue(R::isActive($base, $now));
        $this->assertFalse(R::isActive(['is_active' => 0] + $base, $now));
        $this->assertFalse(R::isActive(['starts_at' => '2026-11-28 12:00:01'] + $base, $now));
        $this->assertTrue(R::isActive(['starts_at' => '2026-11-28 12:00:00'] + $base, $now));
        $this->assertFalse(R::isActive(['ends_at' => '2026-11-28 12:00:00'] + $base, $now));
        $this->assertSame('مجدول', R::status(['starts_at' => '2026-12-01 00:00:00'] + $base, $now));
    }

    public function testValidationMessagesAreArabicAndPerField(): void
    {
        $errors = R::validate(['title' => '', 'placement' => 'x', 'action_type' => 'url', 'cta_label' => '']);
        foreach (['title', 'placement', 'cta_label', 'action_value'] as $k) {
            $this->assertArrayHasKey($k, $errors);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $errors[$k]);
        }
    }

    public function testActiveCap(): void
    {
        $d = ['title' => 'x', 'placement' => 'home_hero', 'is_active' => 1];
        $this->assertArrayHasKey('placement', R::validate($d, ['activeCount' => static fn () => 5]));
        $this->assertArrayNotHasKey('placement', R::validate($d, ['activeCount' => static fn () => 4]));
    }

    private function banner(array $o = []): array
    {
        return $o + ['is_active' => 1, 'starts_at' => null, 'ends_at' => null, 'layout' => 'text', 'image_path' => null, 'platform' => 'all'];
    }

    public function testPlacementAliasesAndNeutralList(): void
    {
        $this->assertSame(['home_strip', 'home_hero', 'store_inline', 'cart_promo'], R::PLACEMENTS);
        $this->assertSame('home_hero', R::normalizePlacement('web_hero'));
        $this->assertSame('home_strip', R::normalizePlacement('web_strip'));
        $this->assertSame('store_inline', R::normalizePlacement('web_inline'));
        $this->assertSame('home_hero', R::normalizePlacement('home_hero'));
        $this->assertSame(['home_hero', 'web_hero'], R::placementSpellings('web_hero'));
        $this->assertArrayNotHasKey('placement', R::validate(['title' => 'x', 'placement' => 'web_hero']));
        $this->assertArrayHasKey('placement', R::validate(['title' => 'x', 'placement' => 'web_nope']));
    }

    public function testEveryHiddenReason(): void
    {
        $now = '2026-12-03 12:00:00';
        $this->assertNull(R::hiddenReason($this->banner(), $now, 'app'));
        $this->assertNull(R::hiddenReason($this->banner(), $now, 'web'));
        $this->assertSame('inactive', R::hiddenReason($this->banner(['is_active' => 0]), $now));
        $this->assertSame('not_started', R::hiddenReason($this->banner(['starts_at' => '2026-12-04 00:00:00']), $now));
        $this->assertSame('expired', R::hiddenReason($this->banner(['ends_at' => '2026-12-03 12:00:00']), $now));
        $this->assertSame('no_image', R::hiddenReason($this->banner(['layout' => 'image']), $now));
        $this->assertSame('no_image', R::hiddenReason($this->banner(['layout' => 'split']), $now));
        $this->assertNull(R::hiddenReason($this->banner(['layout' => 'split', 'image_path' => 'u/a.jpg']), $now));
        $this->assertSame('wrong_platform', R::hiddenReason($this->banner(['platform' => 'app']), $now, 'web'));
        $this->assertNull(R::hiddenReason($this->banner(['platform' => 'app']), $now, 'app'));
        $this->assertNull(R::hiddenReason($this->banner(['platform' => 'app']), $now, null));
    }

    public function testVisibilityObjectForAdmin(): void
    {
        $now = '2026-12-03 12:00:00';
        $all = R::visibility($this->banner(), $now);
        $this->assertTrue($all['visible']);
        $this->assertSame(['app', 'web'], $all['shown_in']);
        $this->assertSame('يظهر في: التطبيق والموقع', $all['label_ar']);
        $app = R::visibility($this->banner(['platform' => 'app']), $now);
        $this->assertTrue($app['visible']);
        $this->assertSame(['app'], $app['shown_in']);
        $this->assertSame('يظهر في: التطبيق فقط', $app['label_ar']);
        $web = R::visibility($this->banner(['platform' => 'web', 'is_active' => 0]), $now);
        $this->assertFalse($web['visible']);
        $this->assertSame('inactive', $web['reason']);
        $this->assertSame('متوقف', $web['reason_ar']);
        $this->assertSame('يظهر في: الموقع فقط', $web['label_ar']);
        $this->assertSame('لم يبدأ بعد', R::visibility($this->banner(['starts_at' => '2027-01-01 00:00:00']), $now)['reason_ar']);
        $this->assertSame('انتهى', R::visibility($this->banner(['ends_at' => '2026-01-01 00:00:00']), $now)['reason_ar']);
        $this->assertSame('لا توجد صورة لقالب الصورة', R::visibility($this->banner(['layout' => 'image']), $now)['reason_ar']);
        $this->assertSame('مقصور على منصة أخرى', R::REASONS_AR['wrong_platform']);
    }
}
