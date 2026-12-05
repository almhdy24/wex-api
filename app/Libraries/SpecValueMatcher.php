<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Maps a typed or legacy spec value to the option it stands for ("32GB", "32 gb", "1TB", "15.6\"", "10th gen").
 * Mirror of wex-web src/utils/specNormalize.js; keep both in step (tests share the same cases).
 */
final class SpecValueMatcher
{
    private const TB   = '(?:tb|tera|terabyte|تيرا|تيرابايت|t)';
    private const GB   = '(?:gb|gig|gigabyte|g|غيغا|قيقا|جيجا|غيغابايت|جيجابايت|)';
    private const INCH = '(?:inch|in|بوصة|بوصه)';
    private const GEN  = '(?:gen|generation|الجيل|جيل|g)';

    public static function key(string $raw): string
    {
        $s = strtr($raw, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        $s = mb_strtolower($s, 'UTF-8');
        $s = str_replace(['٫', '،', ','], '.', $s);
        $s = (string) preg_replace('/[\s"\'″”“’‘_\-–—]+/u', '', $s);
        if ($s === '') {
            return '';
        }
        if (preg_match('/^(\d+(?:\.\d+)?)' . self::TB . '$/u', $s, $m)) {
            return 'n:' . self::num((float) $m[1] * 1024);
        }
        if (preg_match('/^(\d+(?:\.\d+)?)(?:' . self::GB . '|' . self::INCH . ')$/u', $s, $m)) {
            return 'n:' . self::num((float) $m[1]);
        }
        if (preg_match('/^(?:' . self::GEN . ')?(\d+)(?:th|st|nd|rd)?(?:gen|generation|جيل)?$/u', $s, $m)) {
            return 'n:' . self::num((float) $m[1]);
        }
        $t = (string) preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $s);
        $t = str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $t);

        return 't:' . $t;
    }

    /**
     * @param list<array{value:mixed,label?:mixed}> $options
     * @return string|null the option value, or null when nothing (or more than one option) matches
     */
    public static function match(array $options, mixed $raw): ?string
    {
        if (!is_scalar($raw) || is_bool($raw)) {
            return null;
        }
        $r = trim((string) $raw);
        if ($r === '') {
            return null;
        }
        $list = array_map(static fn ($o) => ['value' => (string) $o['value'], 'label' => (string) ($o['label'] ?? '')], $options);
        foreach ($list as $o) {
            if ($o['value'] === $r) {
                return $o['value'];
            }
        }
        foreach ($list as $o) {
            if ($o['label'] === $r) {
                return $o['value'];
            }
        }
        $k = self::key($r);
        if ($k === '') {
            return null;
        }
        $hits = [];
        foreach ($list as $o) {
            if (self::key($o['value']) === $k || self::key($o['label']) === $k) {
                $hits[$o['value']] = true;
            }
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }
}
