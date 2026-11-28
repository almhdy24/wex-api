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
}
