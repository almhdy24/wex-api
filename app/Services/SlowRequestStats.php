<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Hot-spot finder for a shared CPU budget: per route (count, total ms, max ms) for requests slower than 800 ms,
 * plus the 20 slowest single requests. One tiny JSON file in writable/, written only for slow requests (fast
 * requests cost a comparison); no database. Read-only in GET /admin/hosting/status.
 */
final class SlowRequestStats
{
    public const THRESHOLD_MS = 800.0;
    public const KEEP_SLOWEST = 20;
    public const MAX_ROUTES   = 60;

    public static function path(): string
    {
        return WRITEPATH . 'slow_requests.json';
    }

    public static function record(string $route, float $ms): void
    {
        if ($ms <= self::THRESHOLD_MS) {
            return;
        }
        $route = substr($route, 0, 120);
        $fh = @fopen(self::path(), 'c+');
        if ($fh === false) {
            return;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return;
            }
            $raw  = (string) stream_get_contents($fh);
            $data = $raw !== '' ? json_decode($raw, true) : null;
            $data = is_array($data) ? $data : [];
            $routes  = is_array($data['routes'] ?? null) ? $data['routes'] : [];
            $slowest = is_array($data['slowest'] ?? null) ? $data['slowest'] : [];

            $r = $routes[$route] ?? ['count' => 0, 'total_ms' => 0.0, 'max_ms' => 0.0];
            $r['count']++;
            $r['total_ms'] = round($r['total_ms'] + $ms, 1);
            $r['max_ms']   = round(max($r['max_ms'], $ms), 1);
            $routes[$route] = $r;
            if (count($routes) > self::MAX_ROUTES) {
                uasort($routes, static fn ($a, $b) => $b['total_ms'] <=> $a['total_ms']);
                $routes = array_slice($routes, 0, self::MAX_ROUTES, true);
            }

            $slowest[] = ['route' => $route, 'ms' => round($ms, 1), 'at' => gmdate('c')];
            usort($slowest, static fn ($a, $b) => $b['ms'] <=> $a['ms']);
            $slowest = array_slice($slowest, 0, self::KEEP_SLOWEST);

            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode(['routes' => $routes, 'slowest' => $slowest], JSON_UNESCAPED_UNICODE));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }

    /** @return array{routes: array<string,array{count:int,total_ms:float,max_ms:float,avg_ms:float}>, slowest: list<array{route:string,ms:float,at:string}>, threshold_ms: float} */
    public static function read(): array
    {
        $raw  = @file_get_contents(self::path());
        $data = $raw ? json_decode($raw, true) : null;
        $routes = [];
        foreach ((array) ($data['routes'] ?? []) as $k => $r) {
            $n = max(1, (int) ($r['count'] ?? 1));
            $routes[$k] = [
                'count'    => $n,
                'total_ms' => (float) ($r['total_ms'] ?? 0),
                'max_ms'   => (float) ($r['max_ms'] ?? 0),
                'avg_ms'   => round((float) ($r['total_ms'] ?? 0) / $n, 1),
            ];
        }

        $slowest = array_map(static fn ($x) => ['route' => (string) ($x['route'] ?? ''), 'ms' => (float) ($x['ms'] ?? 0), 'at' => (string) ($x['at'] ?? '')], array_values((array) ($data['slowest'] ?? [])));

        return ['routes' => $routes, 'slowest' => $slowest, 'threshold_ms' => self::THRESHOLD_MS];
    }
}
