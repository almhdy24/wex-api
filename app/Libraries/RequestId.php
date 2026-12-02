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

    /**
     * Client-supplied reference contract: exactly 32 hex characters (any case, returned lowercased).
     * Everything else (other lengths, non-hex, whitespace, trailing newline) is rejected and the caller
     * generates its own id; the raw header is never echoed.
     */
    public static function sanitize(string $candidate): ?string
    {
        return preg_match('/\A[0-9a-fA-F]{32}\z/', $candidate) === 1 ? strtolower($candidate) : null;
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
