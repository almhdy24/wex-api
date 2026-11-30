<?php

declare(strict_types=1);

namespace App\Validation\Media;

/** GET /admin/media query: limit (1..50), cursor, q, tag, usage=all|unused|used, sort=newest|oldest|largest, trash=0|1. */
final class MediaListRequest
{
    public const LIMIT_MAX = 50;

    /**
     * @param array<string,mixed> $q
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    public static function check(array $q): array
    {
        $err = [];
        $limit = 24;
        if (isset($q['limit'])) {
            $n = filter_var($q['limit'], FILTER_VALIDATE_INT);
            if ($n === false || $n < 1 || $n > self::LIMIT_MAX) {
                $err['limit'] = lang('Media.limit_range', [1, self::LIMIT_MAX]);
            } else {
                $limit = $n;
            }
        }
        $usage = (string) ($q['usage'] ?? 'all');
        if (!in_array($usage, ['all', 'unused', 'used'], true)) {
            $err['usage'] = lang('Media.filter_invalid');
        }
        $sort = (string) ($q['sort'] ?? 'newest');
        if (!in_array($sort, ['newest', 'oldest', 'largest'], true)) {
            $err['sort'] = lang('Media.filter_invalid');
        }
        $cursor = isset($q['cursor']) && $q['cursor'] !== '' ? (string) $q['cursor'] : null;
        if ($cursor !== null && preg_match('/\A\d{1,12}(\.\d{1,12})?\z/', $cursor) !== 1) {
            $err['cursor'] = lang('Media.filter_invalid');
        }
        $search = trim((string) ($q['q'] ?? ''));
        if (mb_strlen($search) > 60) {
            $err['q'] = lang('Media.filter_invalid');
        }
        $tag = trim((string) ($q['tag'] ?? ''));
        if (mb_strlen($tag) > 30 || str_contains($tag, ',')) {
            $err['tag'] = lang('Media.filter_invalid');
        }

        return [[
            'limit' => $limit, 'usage' => $usage, 'sort' => $sort, 'cursor' => $cursor,
            'q' => $search, 'tag' => mb_strtolower($tag), 'trash' => in_array((string) ($q['trash'] ?? '0'), ['1', 'true'], true),
        ], $err];
    }
}
