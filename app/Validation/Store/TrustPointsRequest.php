<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Libraries\BannedPhrases;

/**
 * Validation of the `trust_points` setting (PATCH /admin/settings): up to 3 points, each
 * {icon, title (max 18), sub (max 30), active}. Text reaching customers goes through the banned-phrase check.
 * `sub` may contain the token {duration} (price lock time, Arabic plural); a text identical to a built-in
 * default (TrustPointsService::DEFAULTS) is accepted as is, so the unchanged default list can be saved back.
 */
final class TrustPointsRequest
{
    public const MAX_POINTS = 3;
    public const MAX_TITLE  = 18;
    public const MAX_SUB    = 30;

    /**
     * @param mixed $value decoded array or JSON string
     * @param list<array{title:string,sub:string}> $defaults texts exempt from the length caps
     * @return array{0:?string,1:?string} [json to store, error message]
     */
    public static function check(mixed $value, array $defaults = []): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($list) || !array_is_list($list) || count($list) > self::MAX_POINTS) {
            return [null, lang('Store.trust_shape', [(string) self::MAX_POINTS])];
        }
        $exemptTitles = array_column($defaults, 'title');
        $exemptSubs   = array_column($defaults, 'sub');
        $out = [];
        foreach ($list as $i => $p) {
            if (!is_array($p)) {
                return [null, lang('Store.trust_shape', [(string) self::MAX_POINTS])];
            }
            $icon  = trim((string) ($p['icon'] ?? ''));
            $title = trim((string) ($p['title'] ?? ''));
            $sub   = trim((string) ($p['sub'] ?? ''));
            if ($icon === '' || preg_match('/\A[a-z0-9_-]{1,30}\z/', $icon) !== 1) {
                return [null, lang('Store.trust_icon', [(string) ($i + 1)])];
            }
            if ($title === '' || (mb_strlen($title) > self::MAX_TITLE && !in_array($title, $exemptTitles, true))) {
                return [null, lang('Store.trust_title', [(string) ($i + 1), (string) self::MAX_TITLE])];
            }
            if (mb_strlen($sub) > self::MAX_SUB && !in_array($sub, $exemptSubs, true)) {
                return [null, lang('Store.trust_sub', [(string) ($i + 1), (string) self::MAX_SUB])];
            }
            if (isset($p['active']) && !is_bool($p['active'])) {
                return [null, lang('Store.trust_shape', [(string) self::MAX_POINTS])];
            }
            foreach ([$title, $sub] as $text) {
                if (($m = BannedPhrases::check($text)) !== null) {
                    return [null, $m];
                }
            }
            $out[] = ['icon' => $icon, 'title' => $title, 'sub' => $sub, 'active' => (bool) ($p['active'] ?? true)];
        }

        return [json_encode($out, JSON_UNESCAPED_UNICODE), null];
    }
}
