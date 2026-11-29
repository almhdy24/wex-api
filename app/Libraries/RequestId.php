<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Per-request correlation id. Set by RequestIdFilter, echoed as X-Request-Id,
 * included in every error body and every error log line.
 */
final class RequestId
{
    private static ?string $current = null;

    /** Accept a client-supplied id only when it is short and harmless. */
    public static function sanitize(string $candidate): ?string
    {
        return preg_match('/\A[A-Za-z0-9._-]{8,64}\z/', $candidate) === 1 ? $candidate : null;
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function set(string $id): void
    {
        self::$current = $id;
    }

    public static function current(): string
    {
        return self::$current ??= self::generate();
    }

    public static function reset(): void
    {
        self::$current = null;
    }
}
