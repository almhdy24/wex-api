<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Short server-side cache for PUBLIC catalog reads (product list, detail, related): one versioned key per request
 * shape, TTL 60 s. Every successful admin write and every new order bumps the version (CatalogCacheBump filter), so
 * a saved product, price, rate or stock change shows on the next request, not after the TTL.
 *
 * Never used for anything per user: cart, price locks, orders, user-state and admin reads are not cached here.
 * Uses the configured CodeIgniter cache handler (file on HelioHost); any cache failure falls back to the live query.
 */
final class CatalogCache
{
    public const TTL = 60;
    private const VERSION_KEY = 'catalog_cache_version';

    public static function version(): string
    {
        try {
            $v = cache()->get(self::VERSION_KEY);
            if (is_string($v) && $v !== '') {
                return $v;
            }
            $v = self::newVersion();
            cache()->save(self::VERSION_KEY, $v, 0);
            return $v;
        } catch (\Throwable) {
            return 'nocache';
        }
    }

    /** Invalidates every cached catalog read (cheap: one key write). */
    public static function bump(): void
    {
        try {
            cache()->save(self::VERSION_KEY, self::newVersion(), 0);
        } catch (\Throwable) {
            // without a cache there is nothing stale to drop
        }
    }

    /**
     * @template T
     * @param array<string,mixed>|string $shape what makes this read unique (route + validated query)
     * @param callable():T $load
     * @return T
     */
    public static function remember(string $name, array|string $shape, callable $load, int $ttl = self::TTL): mixed
    {
        $version = self::version();
        if ($version === 'nocache') {
            return $load();
        }
        $key = 'cat_' . $name . '_' . substr(md5($version . '|' . json_encode($shape)), 0, 24);
        try {
            $hit = cache()->get($key);
            if (is_array($hit) && array_key_exists('v', $hit)) {
                return $hit['v'];
            }
        } catch (\Throwable) {
            return $load();
        }
        $value = $load();
        try {
            cache()->save($key, ['v' => $value], $ttl);
        } catch (\Throwable) {
            // serving the live value is always correct
        }
        return $value;
    }

    private static function newVersion(): string
    {
        return bin2hex(random_bytes(6));
    }
}
