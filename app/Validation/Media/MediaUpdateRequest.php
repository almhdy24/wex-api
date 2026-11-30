<?php

declare(strict_types=1);

namespace App\Validation\Media;

/** PATCH /admin/media/{id}: alt_ar (<=200), title (<=120), tags (<=10 labels of <=30 chars). */
final class MediaUpdateRequest
{
    /**
     * @param array<string,mixed> $in
     * @return array{0:array<string,?string>,1:array<string,string>} [columns to write, errors by field]
     */
    public static function check(array $in): array
    {
        $out = [];
        $err = [];
        foreach (['alt_ar' => 200, 'title' => 120] as $k => $max) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            if ($in[$k] !== null && !is_string($in[$k])) {
                $err[$k] = lang('Media.text_shape');
                continue;
            }
            $v = $in[$k] === null ? '' : trim($in[$k]);
            if (mb_strlen($v) > $max) {
                $err[$k] = lang('Media.text_long', [$max]);
                continue;
            }
            $out[$k] = $v === '' ? null : $v;
        }
        if (array_key_exists('tags', $in)) {
            $tags = self::tags($in['tags']);
            if ($tags === null) {
                $err['tags'] = lang('Media.tags_invalid');
            } else {
                $out['tags'] = $tags === [] ? null : ',' . implode(',', $tags) . ',';
            }
        }
        if ($out === [] && $err === []) {
            $err['body'] = lang('Media.nothing_to_update');
        }

        return [$out, $err];
    }

    /** @return list<string>|null null when invalid */
    public static function tags(mixed $v): ?array
    {
        if ($v === null) {
            return [];
        }
        if (!is_array($v) || !array_is_list($v) || count($v) > 10) {
            return null;
        }
        $out = [];
        foreach ($v as $t) {
            if (!is_string($t)) {
                return null;
            }
            $t = mb_strtolower(trim($t));
            if ($t === '' || mb_strlen($t) > 30 || preg_match('/[,\p{C}]/u', $t) === 1) {
                return null;
            }
            $out[$t] = $t;
        }

        return array_values($out);
    }
}
