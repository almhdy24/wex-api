<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Staff-written page text (docs/PAGES-FORMAT.md): plain text only, a closed set of {{tokens}},
 * banned-phrase and reference-currency screening, and the server-side token rendering used by the public page.
 */
final class PageText
{
    public const MAX_BODY  = 60000;
    public const MAX_TITLE = 120;

    /** The 13 owner policy values (PolicyValues::KEYS) plus the shop facts, brand and the price-lock duration. */
    public const SHOP_TOKENS = ['shop_address', 'shop_phone', 'shop_whatsapp', 'working_hours', 'brand', 'lock_duration', 'lock_hours'];

    /** Block token: the web page and the app render the real account-deletion form where it appears. Never resolved to text here. */
    public const FORM_TOKEN = 'delete_account_form';

    private const MONTHS = [
        'ar' => ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    ];

    /** @return list<string> */
    public static function allowedTokens(): array
    {
        return array_merge(PolicyValues::KEYS, self::SHOP_TOKENS, [self::FORM_TOKEN]);
    }

    /** Strips tags and control characters, unifies newlines, trims. */
    public static function sanitize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = strip_tags($text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;

        return trim($text);
    }

    /** @return list<string> unknown token names, first-seen order, unique */
    public static function unknownTokens(string $text): array
    {
        if (preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/u', $text, $m) < 1) {
            return [];
        }
        $allowed = self::allowedTokens();

        return array_values(array_unique(array_filter($m[1], static fn (string $t): bool => !in_array($t, $allowed, true))));
    }

    /** True when the text carries a link scheme other than https:, mailto: or tel:. */
    public static function hasForbiddenLink(string $text): bool
    {
        return preg_match('/(?:^|[^a-z0-9])(?:javascript|data|vbscript|file|ftp|http|blob)\s*:/iu', $text) === 1;
    }

    /**
     * Field => message for one text field (title or body). Empty map = clean.
     *
     * @return array<string,string>
     */
    public static function check(string $field, string $text, int $max): array
    {
        if (mb_strlen($text) > $max) {
            return [$field => lang('Pages.too_long', [$max])];
        }
        if (($m = BannedPhrases::check($text)) !== null) {
            return [$field => $m];
        }
        if (($m = ReferenceCurrencyWords::check($text)) !== null) {
            return [$field => $m];
        }
        if (($bad = self::unknownTokens($text)) !== []) {
            return [$field => lang('Pages.unknown_tokens', [implode('، ', array_map(static fn (string $t): string => '{{' . $t . '}}', $bad))])];
        }
        if (self::hasForbiddenLink($text)) {
            return [$field => lang('Pages.forbidden_link')];
        }

        return [];
    }

    /** "2026-11-30" -> "30 نوفمبر 2026" / "30 November 2026" ('' when not a date). */
    public static function formatDate(?string $iso, string $lang): string
    {
        if ($iso === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 12) {
            return '';
        }

        return (int) $m[3] . ' ' . self::MONTHS[$lang === 'en' ? 'en' : 'ar'][(int) $m[2] - 1] . ' ' . $m[1];
    }

    /**
     * Public rendering: every allowed token replaced ('—' when the fact is not set), except the block token
     * {{delete_account_form}}, which stays in the text for the client to replace with the real form.
     */
    public static function render(string $text, string $lang = 'ar'): string
    {
        if (!str_contains($text, '{{')) {
            return $text;
        }
        $lang     = $lang === 'en' ? 'en' : 'ar';
        $settings = new \App\Services\SettingService();
        $hours    = (int) round((float) $settings->get('lock_hours', '4'));
        $hours    = max(1, $hours);
        $lock     = $lang === 'en' ? ($hours === 1 ? '1 hour' : $hours . ' hours') : ArabicDuration::hours($hours);
        $map      = [
            'lock_duration' => $lock,
            'lock_hours'    => $lock,
            'brand'         => trim((string) $settings->get('shop_name', '')) ?: 'Wex Technology',
        ];
        foreach (['shop_address', 'shop_phone', 'shop_whatsapp', 'working_hours'] as $k) {
            $map[$k] = trim((string) $settings->get($k, '')) ?: '—';
        }
        foreach ((new \App\Services\PolicyValuesService())->effective() as $k => $v) {
            $s = is_array($v) ? (string) ($v[$lang] ?? '') : (string) $v;
            if (is_array($v) && trim($s) === '') {
                $s = (string) ($v['ar'] ?? '');
            }
            if ($k === 'effective_date') {
                $s = self::formatDate($s, $lang);
            }
            $s       = trim((string) preg_replace('/[.\x{060C}\x{061B},;]+$/u', '', trim($s)));
            $map[$k] = $s !== '' ? $s : '—';
        }

        return preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/u',
            static fn (array $m): string => $map[$m[1]] ?? $m[0],
            $text
        ) ?? $text;
    }
}
