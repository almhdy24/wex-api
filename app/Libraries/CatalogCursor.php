<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Opaque, signed list cursor. Carries only the last product id, the sort and a hash of the filter
 * set (never prices or other row values); the server re-reads the sort values of that row.
 */
final class CatalogCursor
{
    public static function encode(int $id, string $sort, array $filters): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode(['i' => $id, 's' => $sort, 'f' => self::filterHash($filters)])), '+/', '-_'), '=');

        return $payload . '.' . self::sign($payload);
    }

    /** @return array{id:int,sort:string}|null null when malformed, tampered with, or for other filters */
    public static function decode(string $cursor, string $sort, array $filters): ?array
    {
        $parts = explode('.', $cursor);
        if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
            return null;
        }
        $d = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($d) || !isset($d['i'], $d['s'], $d['f']) || !is_int($d['i']) || $d['s'] !== $sort || $d['f'] !== self::filterHash($filters)) {
            return null;
        }

        return ['id' => $d['i'], 'sort' => $d['s']];
    }

    public static function filterHash(array $filters): string
    {
        unset($filters['cursor'], $filters['limit'], $filters['cursor_mode'], $filters['sort']);
        $norm = static function (mixed $v) use (&$norm) {
            if (is_array($v)) {
                ksort($v);
                return array_map($norm, $v);
            }
            return $v;
        };

        return substr(md5((string) json_encode($norm($filters))), 0, 10);
    }

    private static function sign(string $payload): string
    {
        $secret = (string) env('encryption.key', env('JWT_SECRET', '')) ?: 'wex-catalog-cursor';

        return substr(hash_hmac('sha256', $payload, $secret), 0, 20);
    }
}
