<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ArabicDuration;

/**
 * Trust points shown under the price on the product screen (GET /app-config -> trust_points).
 * Stored in setting `trust_points` (JSON list, max 3). When the setting was never saved the built-in defaults apply.
 * Rendering fills {duration} with the price-lock time (setting lock_hours, Arabic plural) and the address default
 * with the short store address (the sub key is omitted when the address is empty).
 */
final class TrustPointsService
{
    /** Built-in defaults: sub '{duration}' / '{address}' tokens are filled at render time. */
    public const DEFAULTS = [
        ['icon' => 'banknote', 'title' => 'السعر بالجنيه', 'sub' => 'يُثبَّت {duration} بعد الطلب', 'active' => true],
        ['icon' => 'landmark', 'title' => 'الدفع بالتحويل', 'sub' => 'يُؤكَّد بعد التحقق من الإشعار', 'active' => true],
        ['icon' => 'map-pin', 'title' => 'الاستلام والتوصيل', 'sub' => '{address}', 'active' => true],
    ];

    /**
     * @param array<string,mixed> $settings key => raw value (trust_points, lock_hours, shop_address)
     * @return list<array{icon:string,title:string,sub?:string,active:bool}> every stored point (active or not), tokens filled
     */
    public static function all(array $settings): array
    {
        $raw  = $settings['trust_points'] ?? null;
        $list = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if (!is_array($list)) {
            $list = self::DEFAULTS;
        }
        $hours   = isset($settings['lock_hours']) ? max(1, (int) $settings['lock_hours']) : 4;
        $address = self::shortAddress((string) ($settings['shop_address'] ?? ''));
        $out = [];
        foreach (array_slice($list, 0, 3) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $sub = strtr((string) ($p['sub'] ?? ''), ['{duration}' => ArabicDuration::hours($hours), '{address}' => $address]);
            $point = ['icon' => (string) ($p['icon'] ?? ''), 'title' => (string) ($p['title'] ?? '')];
            if (trim($sub) !== '') {
                $point['sub'] = trim($sub); // the key is omitted when there is nothing to say (empty address)
            }
            $point['active'] = (bool) ($p['active'] ?? true);
            $out[] = $point;
        }

        return $out;
    }

    /** Public list: active points only. */
    public static function active(array $settings): array
    {
        return array_values(array_filter(self::all($settings), static fn (array $p): bool => $p['active']));
    }

    /** One line, at most 30 characters (cut at a word boundary). */
    public static function shortAddress(string $address): string
    {
        $a = trim((string) preg_replace('/\s+/u', ' ', $address));
        if (mb_strlen($a) <= 30) {
            return $a;
        }
        $cut = mb_substr($a, 0, 30);
        $sp  = mb_strrpos($cut, ' ');
        if ($sp !== false && $sp >= 8) {
            $cut = mb_substr($cut, 0, $sp);
        }

        return rtrim($cut, " \u{060C}\x2C");
    }
}
