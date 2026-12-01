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
    /** Policy pages a trust point may open (the client maps the key to its own screen/URL). */
    public const TARGETS = ['returns', 'terms', 'delivery', 'privacy', 'contact'];

    /**
     * Built-in defaults: sub '{duration}' / '{address}' tokens are filled at render time. Titles are the owner's
     * wording and are longer than the 18-character cap for NEW admin input: TrustPointsRequest accepts exactly these
     * titles unchanged (so the list can be saved back) and enforces the cap on every other title.
     */
    public const DEFAULTS = [
        ['icon' => 'shield-check', 'title' => 'عاين الجهاز عند الاستلام', 'sub' => '', 'target' => 'returns', 'active' => true],
        ['icon' => 'landmark', 'title' => 'ادفع بالتحويل البنكي', 'sub' => 'يُؤكَّد بعد التحقق من الإشعار', 'target' => 'terms', 'active' => true],
        ['icon' => 'truck', 'title' => 'استلام من المحل أو توصيل', 'sub' => '{address}', 'target' => 'delivery', 'active' => true],
    ];

    /** The titles shipped as defaults (exempt from the 18-character cap). @return list<string> */
    public static function defaultTitles(): array
    {
        return array_column(self::DEFAULTS, 'title');
    }

    /**
     * @param array<string,mixed> $settings key => raw value (trust_points, lock_hours, shop_address)
     * @return list<array{icon:string,title:string,sub?:string,active:bool,target?:string}> every stored point (active or not), tokens filled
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
            if (in_array($p['target'] ?? null, self::TARGETS, true)) {
                $point['target'] = (string) $p['target'];
            }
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
