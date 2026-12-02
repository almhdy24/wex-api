<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Libraries\BannedPhrases;
use App\Libraries\PolicyValues;
use App\Libraries\ReferenceCurrencyWords;
use App\Libraries\ReturnsPolicyGuard;
use App\Services\PolicyValuesService;

/**
 * Validation of the `policy_values` setting (PATCH /admin/settings): an object holding only the 13 policy keys,
 * each a string (<= 1000 chars) or {ar,en} strings; effective_date is YYYY-MM-DD or empty; grace_days 1..90 and
 * retention_days 30..3650 (the ranges of the account_deletion_grace_days / order_retention_days settings).
 * Keys that are sent merge over the stored object; an empty value falls back to the built-in default.
 */
final class PolicyValuesRequest
{
    private const RANGES = ['grace_days' => [1, 90], 'retention_days' => [30, 3650]];

    /**
     * @param mixed $value decoded object or JSON string
     * @param array<string,mixed> $stored current stored object
     * @return array{0:?array<string,mixed>,1:?string,2:array<string,string>} [merged object, error, settings to sync]
     */
    public static function check(mixed $value, array $stored): array
    {
        $in = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($in) || ($in !== [] && array_is_list($in))) {
            return [null, lang('Pages.pv_shape'), []];
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($in)), PolicyValues::KEYS));
        if ($unknown !== []) {
            return [null, lang('Pages.pv_unknown_keys', [implode('، ', $unknown)]), []];
        }
        $merged = $stored;
        $sync   = [];
        foreach ($in as $k => $v) {
            if (isset(self::RANGES[$k])) {
                [$min, $max] = self::RANGES[$k];
                $s = is_int($v) ? (string) $v : (is_string($v) ? trim($v) : '');
                $n = filter_var($s, FILTER_VALIDATE_INT);
                if ($n === false || $n < $min || $n > $max) {
                    return [null, $k . ': ' . lang('Pages.pv_days', [$min, $max]), []];
                }
                $merged[$k] = (string) $n;
                $sync[PolicyValuesService::SYNCED[$k]] = (string) $n;
                continue;
            }
            $clean = self::text($v);
            if ($clean === null) {
                return [null, $k . ': ' . lang('Pages.pv_value', [PolicyValues::MAX_LEN]), []];
            }
            $texts = is_array($clean) ? array_values($clean) : [$clean];
            foreach ($texts as $t) {
                if (str_contains($t, '{{')) {
                    return [null, $k . ': ' . lang('Pages.pv_token'), []];
                }
                if (($m = BannedPhrases::check($t) ?? ReferenceCurrencyWords::check($t) ?? ReturnsPolicyGuard::message($t)) !== null) {
                    return [null, $k . ': ' . $m, []];
                }
            }
            if ($k === 'effective_date' && $clean !== '' && !self::isDate((string) $clean)) {
                return [null, $k . ': ' . lang('Pages.date_invalid'), []];
            }
            $merged[$k] = $clean;
        }

        return [$merged, null, $sync];
    }

    /** @return string|array{ar:string,en:string}|null null = invalid */
    private static function text(mixed $v): string|array|null
    {
        $ok = static fn (mixed $s): bool => is_string($s) && mb_strlen($s) <= PolicyValues::MAX_LEN;
        if ($ok($v)) {
            return trim(strip_tags($v));
        }
        if (is_array($v) && !array_is_list($v) && array_diff(array_keys($v), ['ar', 'en']) === []) {
            $out = [];
            foreach (['ar', 'en'] as $l) {
                $s = $v[$l] ?? '';
                if (!$ok($s)) {
                    return null;
                }
                $out[$l] = trim(strip_tags($s));
            }

            return $out;
        }

        return null;
    }

    private static function isDate(string $s): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);

        return $d !== false && $d->format('Y-m-d') === $s;
    }
}
