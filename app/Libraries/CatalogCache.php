<?php

declare(strict_types=1);

namespace App\Libraries;

/** Versioned public reads only. Never cache a cart, order, authenticated state or payment here. */
final class CatalogCache
{
    public const TTL = 60;
    private const VERSION_KEY = 'catalog_cache_version';
    private const GRACE_SECONDS = 60;
    private const WAIT_NS = 150_000_000;

    public static function version(): string
    {
        try {
            $v = cache()->get(self::VERSION_KEY);
            if (is_string($v) && $v !== '') {
                return $v;
            }
            // All workers starting with an empty cache must choose the same generation.
            $lock = self::lock('version');
            if (!$lock) {
                return 'nocache';
            }
            try {
                $v = cache()->get(self::VERSION_KEY);
                if (is_string($v) && $v !== '') {
                    return $v;
                }
                $v = bin2hex(random_bytes(6));
                return cache()->save(self::VERSION_KEY, $v, 0) ? $v : 'nocache';
            } finally {
                fclose($lock);
            }
        } catch (\Throwable) {
            return 'nocache';
        }
    }

    /** A successful write invalidates both the fresh and fallback values. */
    public static function bump(): void
    {
        try {
            cache()->save(self::VERSION_KEY, bin2hex(random_bytes(6)), 0);
        } catch (\Throwable) {
            // A cache failure must not break a successful write.
        }
    }

    /**
     * @template T
     * @param array<mixed>|string $shape
     * @param callable():T $load
     * @param bool|null $stale Set for a public response which must bypass HTTP caching.
     * @return T
     */
    public static function remember(string $name, array|string $shape, callable $load, int $ttl = self::TTL, ?bool &$stale = null): mixed
    {
        $stale = false;
        $version = self::version();
        if ($version === 'nocache' || $ttl <= 0) {
            return $load();
        }
        $digest = substr(md5($version . '|' . json_encode($shape)), 0, 24);
        $key = 'cat_' . $name . '_' . $digest;
        $hit = self::read($key);
        if ($hit !== null && $hit['until'] > time()) {
            return $hit['v'];
        }

        // A fixed number of lock files bounds storage even with arbitrary search terms.
        $lock = self::lock(substr($digest, 0, 2));
        if ($lock === false) {
            return $load(); // no writable lock directory
        }
        $grace = in_array($name, ['list', 'list_cursor', 'detail', 'related'], true) ? self::GRACE_SECONDS : 0;
        try {
            // A peer may have refreshed or invalidated the entry while we waited.
            if (self::version() !== $version) {
                return $load();
            }
            $hit = self::read($key);
            if ($hit !== null && $hit['until'] > time()) {
                return $hit['v'];
            }
            try {
                if ($lock === null) {
                    throw new DatabaseCapacity('Catalog refresh in progress');
                }
                if ((self::read($key . '_busy')['until'] ?? 0) > time()) {
                    throw new DatabaseCapacity('Catalog retry delayed');
                }
                $value = $load();
            } catch (\Throwable $e) {
                if (!DatabaseCapacity::exhausted($e)) {
                    throw $e;
                }
                if (!$e instanceof DatabaseCapacity) {
                    // One refused connection should not turn every queued reader into another attempt.
                    try {
                        cache()->save($key . '_busy', ['v' => true, 'until' => time() + DatabaseCapacity::RETRY_SECONDS], DatabaseCapacity::RETRY_SECONDS);
                    } catch (\Throwable) {
                        // Preserve the original error.
                    }
                }
                if ($hit === null || !$grace
                    || $hit['until'] + $grace <= time() || self::version() !== $version) {
                    throw $e;
                }
                $stale = true;
                log_message('warning', 'Catalog capacity fallback for {route}', ['route' => $name]);
                return $hit['v'];
            }
            try {
                cache()->save($key, ['v' => $value, 'until' => time() + $ttl], $ttl + $grace);
            } catch (\Throwable) {
                // The live read already succeeded.
            }
            return $value;
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private static function read(string $key): ?array
    {
        try {
            $entry = cache()->get($key);
            return is_array($entry) && isset($entry['until']) && array_key_exists('v', $entry) ? $entry : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return resource|false|null Held until close, false on unavailable storage, null on timeout. */
    private static function lock(string $slot)
    {
        $file = @fopen(WRITEPATH . 'catalog-' . $slot . '.lock', 'c');
        if ($file === false) {
            return false;
        }
        $deadline = hrtime(true) + self::WAIT_NS;
        do {
            if (flock($file, LOCK_EX | LOCK_NB, $blocked)) {
                return $file;
            }
            if (!$blocked) {
                fclose($file);
                return false;
            }
            usleep(5000);
        } while (hrtime(true) < $deadline);
        fclose($file);
        return null;
    }
}
