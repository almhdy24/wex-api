<?php
// Plain PHP assertions (no framework boot): php tests/promotions_check.php
require __DIR__ . '/../app/Libraries/SafeUrl.php';
require __DIR__ . '/../app/Libraries/BannedPhrases.php';
require __DIR__ . '/../app/Libraries/PromotionRules.php';

use App\Libraries\PromotionRules as R;

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

$now = '2026-11-28 12:00:00';
$base = ['is_active' => 1, 'starts_at' => null, 'ends_at' => null];

// Schedule filter
check('active open-ended', R::isActive($base, $now));
check('inactive flag hides', !R::isActive(['is_active' => 0] + $base, $now));
check('before start hidden', !R::isActive(['starts_at' => '2026-11-28 12:00:01'] + $base, $now));
check('at start visible', R::isActive(['starts_at' => '2026-11-28 12:00:00'] + $base, $now));
check('at end hidden (end exclusive)', !R::isActive(['ends_at' => '2026-11-28 12:00:00'] + $base, $now));
check('after end hidden', !R::isActive(['ends_at' => '2026-11-27 00:00:00'] + $base, $now));
check('status scheduled', R::status(['starts_at' => '2026-12-01 00:00:00'] + $base, $now) === 'مجدول');
check('status active', R::status($base, $now) === 'نشط');
check('status ended', R::status(['ends_at' => '2026-11-01 00:00:00'] + $base, $now) === 'منتهي');
check('status paused', R::status(['is_active' => 0] + $base, $now) === 'متوقف');
check('platform all matches app', R::matchesPlatform(['platform' => 'all'], 'app'));
check('platform web excludes app', !R::matchesPlatform(['platform' => 'web'], 'app'));
check('no platform filter matches all', R::matchesPlatform(['platform' => 'web'], null));

// Validation
$ok = ['title' => 'عرض', 'placement' => 'home_hero', 'layout' => 'text', 'theme' => 'ink', 'platform' => 'all', 'action_type' => 'none', 'is_active' => 1];
check('valid minimal', R::validate($ok) === []);
check('title required', isset(R::validate(['title' => ''] + $ok)['title']));
check('title max 60', isset(R::validate(['title' => str_repeat('ا', 61)] + $ok)['title']));
check('subtitle max 120', isset(R::validate(['subtitle' => str_repeat('ا', 121)] + $ok)['subtitle']));
check('badge max 24', isset(R::validate(['badge_text' => str_repeat('ا', 25)] + $ok)['badge_text']));
check('cta required when action set', isset(R::validate(['action_type' => 'filter', 'action_value' => 'x'] + $ok)['cta_label']));
check('action value required', isset(R::validate(['action_type' => 'url', 'cta_label' => 'افتح'] + $ok)['action_value']));
check('url must be https', isset(R::validate(['action_type' => 'url', 'cta_label' => 'افتح', 'action_value' => 'http://x.com'] + $ok)['action_value']));
check('url https ok', !isset(R::validate(['action_type' => 'url', 'cta_label' => 'افتح', 'action_value' => 'https://wex-technology.com/p'] + $ok)['action_value']));
check('javascript url rejected', isset(R::validate(['action_type' => 'url', 'cta_label' => 'افتح', 'action_value' => 'javascript:alert(1)'] + $ok)['action_value']));
check('product must exist', isset(R::validate(['action_type' => 'product', 'cta_label' => 'عرض', 'action_value' => '999'] + $ok, ['productExists' => fn ($v) => false])['action_value']));
check('product exists ok', !isset(R::validate(['action_type' => 'product', 'cta_label' => 'عرض', 'action_value' => '5'] + $ok, ['productExists' => fn ($v) => true])['action_value']));
check('category must exist', isset(R::validate(['action_type' => 'category', 'cta_label' => 'عرض', 'action_value' => 'zzz'] + $ok, ['categoryExists' => fn ($v) => false])['action_value']));
check('ends after starts', isset(R::validate(['starts_at' => '2026-12-02 00:00:00', 'ends_at' => '2026-12-01 00:00:00'] + $ok)['ends_at']));
check('image layout needs image', isset(R::validate(['layout' => 'split'] + $ok, ['hasImage' => fn () => false])['image']));
check('image layout with image ok', !isset(R::validate(['layout' => 'image'] + $ok, ['hasImage' => fn () => true])['image']));
check('max 5 active per placement', isset(R::validate($ok, ['activeCount' => fn ($p, $i) => 5])['placement']));
check('4 active still allows one more', !isset(R::validate($ok, ['activeCount' => fn ($p, $i) => 4])['placement']));
check('inactive promo skips the cap', !isset(R::validate(['is_active' => 0] + $ok, ['activeCount' => fn ($p, $i) => 9])['placement']));
check('bad placement', isset(R::validate(['placement' => 'nope'] + $ok)['placement']));
foreach (R::validate(['title' => '', 'placement' => 'x', 'layout' => 'q', 'action_type' => 'url', 'cta_label' => '']) as $k => $msg) {
    check("arabic message for $k", (bool) preg_match('/\p{Arabic}/u', $msg));
}

check('theme navy accepted', !isset(R::validate(['theme' => 'navy'] + $ok)['theme']));
check('legacy theme teal still accepted', !isset(R::validate(['theme' => 'teal'] + $ok)['theme']));
check('teal normalizes to navy', R::normalizeTheme('teal') === 'navy');
check('empty theme defaults to ink', R::normalizeTheme(null) === 'ink');
check('unknown theme rejected', isset(R::validate(['theme' => 'violet'] + $ok)['theme']));

echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
