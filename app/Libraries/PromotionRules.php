<?php

namespace App\Libraries;

/**
 * Pure rules for promotions (no framework boot, no DB): schedule filter, status label and validation.
 * Used by PromotionService and by tests/promotions_check.php.
 */
final class PromotionRules
{
    public const PLACEMENTS = ['home_strip', 'home_hero', 'store_inline', 'cart_promo', 'web_strip', 'web_hero', 'web_inline'];
    public const ACTIONS    = ['product', 'category', 'filter', 'url', 'whatsapp', 'none'];
    public const LAYOUTS    = ['text', 'image', 'split'];
    public const THEMES     = ['ink', 'navy', 'sun', 'paper'];

    /** Old theme names still accepted from older clients; stored and served as the new name. */
    public const LEGACY_THEMES = ['teal' => 'navy'];

    public static function normalizeTheme(?string $t): string
    {
        $t = (string) ($t ?: 'ink');

        return self::LEGACY_THEMES[$t] ?? $t;
    }
    public const PLATFORMS  = ['all', 'app', 'web'];
    public const MAX_ACTIVE_PER_PLACEMENT = 5;
    public const COPY_PREFIX  = 'نسخة:';
    public const MAX_TITLE    = 40;
    public const MAX_SUBTITLE = 90;
    public const MAX_IMAGE_BYTES = 614400; // 600 KB

    /** Is the promo visible at $now (UTC 'Y-m-d H:i:s')? Null bounds are open-ended. */
    public static function isActive(array $p, string $now): bool
    {
        if (empty($p['is_active'])) {
            return false;
        }
        if (!empty($p['starts_at']) && $now < $p['starts_at']) {
            return false;
        }
        if (!empty($p['ends_at']) && $now >= $p['ends_at']) {
            return false;
        }

        return true;
    }

    /** Admin status label: مجدول / نشط / منتهي / متوقف. */
    public static function status(array $p, string $now): string
    {
        if (!empty($p['ends_at']) && $now >= $p['ends_at']) {
            return 'منتهي';
        }
        if (empty($p['is_active'])) {
            return 'متوقف';
        }
        if (!empty($p['starts_at']) && $now < $p['starts_at']) {
            return 'مجدول';
        }

        return 'نشط';
    }

    /** Does the promo target $platform ('app'|'web')? */
    public static function matchesPlatform(array $p, ?string $platform): bool
    {
        $target = $p['platform'] ?? 'all';

        return $platform === null || $platform === '' || $target === 'all' || $target === $platform;
    }

    /**
     * Validates input. Returns field => Arabic message (empty = valid).
     *
     * $ctx callables (all optional): productExists(string $v): bool, categoryExists(string $v): bool,
     * activeCount(string $placement, ?int $ignoreId): int, hasImage(): bool.
     *
     * @return array<string,string>
     */
    public static function validate(array $d, array $ctx = [], ?int $ignoreId = null): array
    {
        $e = [];
        $len = static fn ($v) => mb_strlen((string) $v);

        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '') {
            $e['title'] = 'عنوان العرض مطلوب';
        } elseif ($len($title) > self::MAX_TITLE) {
            $e['title'] = 'العنوان يجب ألا يتجاوز ' . self::MAX_TITLE . ' حرفاً';
        }
        // "نسخة:" is the prefix a duplicate gets: it must be renamed before it can go live.
        if (!empty($d['is_active']) && str_starts_with($title, self::COPY_PREFIX)) {
            $e['title'] ??= 'غيّر عنوان النسخة (يبدأ بـ «نسخة:») قبل التفعيل';
        }
        if (isset($d['subtitle']) && $len($d['subtitle']) > self::MAX_SUBTITLE) {
            $e['subtitle'] = 'الوصف يجب ألا يزيد عن ' . self::MAX_SUBTITLE . ' حرفاً';
        }
        if (isset($d['badge_text']) && $len($d['badge_text']) > 24) {
            $e['badge_text'] = 'الشارة يجب ألا تزيد عن 24 حرفاً';
        }
        if (isset($d['cta_label']) && $len($d['cta_label']) > 24) {
            $e['cta_label'] = 'نص الزر يجب ألا يزيد عن 24 حرفاً';
        }

        foreach (BannedPhrases::checkFields($d, ['title', 'subtitle', 'badge_text', 'cta_label', 'image_alt']) as $f => $msg) {
            $e[$f] ??= $msg;
        }

        $placement = (string) ($d['placement'] ?? '');
        if (!in_array($placement, self::PLACEMENTS, true)) {
            $e['placement'] = 'اختر مكان ظهور العرض';
        }
        $layout = (string) ($d['layout'] ?? 'text');
        if (!in_array($layout, self::LAYOUTS, true)) {
            $e['layout'] = 'شكل العرض غير صالح';
        }
        if (!in_array(self::normalizeTheme($d['theme'] ?? null), self::THEMES, true)) {
            $e['theme'] = 'اللون غير صالح';
        }
        if (!in_array((string) ($d['platform'] ?? 'all'), self::PLATFORMS, true)) {
            $e['platform'] = 'المنصة غير صالحة';
        }

        $action = (string) ($d['action_type'] ?? 'none');
        $value  = trim((string) ($d['action_value'] ?? ''));
        if (!in_array($action, self::ACTIONS, true)) {
            $e['action_type'] = 'نوع الإجراء غير صالح';
        } elseif ($action !== 'none') {
            if (trim((string) ($d['cta_label'] ?? '')) === '') {
                $e['cta_label'] = 'اكتب نص الزر عند اختيار إجراء';
            }
            if ($value === '') {
                $e['action_value'] = 'قيمة الإجراء مطلوبة';
            } elseif ($action === 'url' && !(preg_match('#^https://[^\s]+$#i', $value) && SafeUrl::isSafeLink($value))) {
                $e['action_value'] = 'أدخل رابطاً صحيحاً يبدأ https://';
            } elseif ($action === 'product' && isset($ctx['productExists']) && !$ctx['productExists']($value)) {
                $e['action_value'] = 'المنتج المحدد غير موجود';
            } elseif ($action === 'category' && isset($ctx['categoryExists']) && !$ctx['categoryExists']($value)) {
                $e['action_value'] = 'الفئة المحددة غير موجودة';
            } elseif (in_array($action, ['filter', 'whatsapp'], true) && $len($value) > 300) {
                $e['action_value'] = 'نص الإجراء أطول من المسموح';
            }
        }

        $starts = $d['starts_at'] ?? null;
        $ends   = $d['ends_at'] ?? null;
        foreach (['starts_at' => $starts, 'ends_at' => $ends] as $k => $v) {
            if ($v !== null && $v !== '' && strtotime((string) $v) === false) {
                $e[$k] = 'تاريخ غير صالح';
            }
        }
        if (!isset($e['starts_at']) && !isset($e['ends_at']) && $starts && $ends && strtotime((string) $ends) <= strtotime((string) $starts)) {
            $e['ends_at'] = 'تاريخ الانتهاء يجب أن يكون بعد تاريخ البداية';
        }

        if (in_array($layout, ['image', 'split'], true) && isset($ctx['hasImage']) && !$ctx['hasImage']()) {
            $e['image'] = 'هذا الشكل يحتاج صورة';
        }

        if (!isset($e['placement']) && !empty($d['is_active']) && isset($ctx['activeCount'])
            && $ctx['activeCount']($placement, $ignoreId) >= self::MAX_ACTIVE_PER_PLACEMENT) {
            $e['placement'] = 'الحد الأقصى ' . self::MAX_ACTIVE_PER_PLACEMENT . ' عروض نشطة في هذا المكان';
        }

        return $e;
    }
}
