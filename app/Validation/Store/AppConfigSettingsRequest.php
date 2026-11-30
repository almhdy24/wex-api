<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Libraries\SafeUrl;

/**
 * Validation of the app-config settings keys accepted by the admin settings endpoint (PATCH /admin/settings).
 * Not an HTTP request class of its own: SettingService calls check() with the whole payload.
 */
final class AppConfigSettingsRequest
{
    public const KEYS = [
        'min_supported_version', 'latest_version', 'maintenance_message_ar',
        'store_hours', 'feature_flags',
        'policy_url_privacy', 'policy_url_terms', 'policy_url_returns', 'policy_url_delivery', 'policy_url_delete_account', 'policy_url_contact',
        'store_url',
    ];

    /** Flags clients understand; unknown flags are rejected so typos do not silently do nothing. */
    public const FLAGS = ['wishlist', 'alerts', 'coupons', 'compare', 'reorder'];

    public const FLAG_DEFAULTS = ['wishlist' => true, 'alerts' => true, 'coupons' => true, 'compare' => true, 'reorder' => true];

    public static function isVersion(string $v): bool
    {
        return preg_match('/\A\d{1,3}\.\d{1,3}\.\d{1,3}\z/', $v) === 1;
    }

    public static function isHttpsUrl(string $s): bool
    {
        return strlen($s) <= 255 && preg_match('#\Ahttps://[^\s/]+(/\S*)?\z#i', $s) === 1
            && filter_var($s, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:array<string,string>,1:array<string,string>} [clean values to store, errors by key]
     */
    public static function check(array $data): array
    {
        $clean = [];
        $errors = [];
        foreach (self::KEYS as $k) {
            if (!array_key_exists($k, $data)) {
                continue;
            }
            $v = $data[$k];
            switch ($k) {
                case 'min_supported_version':
                case 'latest_version':
                    $s = is_string($v) ? trim($v) : '';
                    if (!self::isVersion($s)) {
                        $errors[$k] = lang('Store.cfg_version');
                    } else {
                        $clean[$k] = $s;
                    }
                    break;
                case 'maintenance_message_ar':
                    $s = is_string($v) ? StoreRequest::cleanText($v, 200) : '';
                    if ($s === '' && $v !== '' && $v !== null) {
                        $errors[$k] = lang('Store.cfg_message');
                    } else {
                        $clean[$k] = $s;
                    }
                    break;
                case 'store_hours':
                    $r = self::hours($v);
                    $r === null ? $errors[$k] = lang('Store.cfg_hours') : $clean[$k] = $r;
                    break;
                case 'feature_flags':
                    $r = self::flags($v);
                    $r === null ? $errors[$k] = lang('Store.cfg_flags') : $clean[$k] = $r;
                    break;
                case 'store_url':
                    $s = is_string($v) ? trim($v) : '';
                    if ($s !== '' && !self::isHttpsUrl($s)) {
                        $errors[$k] = lang('Store.cfg_store_url');
                    } else {
                        $clean[$k] = $s;
                    }
                    break;
                default: // policy_url_*
                    $s = is_string($v) ? trim($v) : '';
                    if ($s === '' || !SafeUrl::isSafeLink($s) || strlen($s) > 255) {
                        $errors[$k] = lang('Store.cfg_url');
                    } else {
                        $clean[$k] = $s;
                    }
            }
        }
        if (isset($clean['min_supported_version'], $clean['latest_version'])
            && version_compare($clean['min_supported_version'], $clean['latest_version'], '>')) {
            $errors['min_supported_version'] = lang('Store.cfg_version_order');
        }

        return [$clean, $errors];
    }

    /** {"1":{"open":"09:00","close":"21:00"},"5":null}: ISO weekdays 1..7; JSON string or array. */
    private static function hours(mixed $v): ?string
    {
        if ($v === '' || $v === null) {
            return '';
        }
        $a = is_string($v) ? json_decode($v, true) : $v;
        if (!is_array($a)) {
            return null;
        }
        $out = [];
        foreach ($a as $day => $slot) {
            if (!in_array((string) $day, ['1', '2', '3', '4', '5', '6', '7'], true)) {
                return null;
            }
            if ($slot === null) {
                $out[(string) $day] = null;
                continue;
            }
            if (!is_array($slot) || !isset($slot['open'], $slot['close'])
                || !is_string($slot['open']) || !is_string($slot['close'])
                || !preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $slot['open']) || !preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $slot['close'])) {
                return null;
            }
            $out[(string) $day] = ['open' => $slot['open'], 'close' => $slot['close']];
        }

        return json_encode($out, JSON_UNESCAPED_UNICODE) ?: null;
    }

    private static function flags(mixed $v): ?string
    {
        $a = is_string($v) ? json_decode($v, true) : $v;
        if (!is_array($a)) {
            return null;
        }
        $out = [];
        foreach ($a as $k => $on) {
            if (!is_string($k) || !in_array($k, self::FLAGS, true) || !is_bool($on)) {
                return null;
            }
            $out[$k] = $on;
        }

        return json_encode($out) ?: null;
    }
}
