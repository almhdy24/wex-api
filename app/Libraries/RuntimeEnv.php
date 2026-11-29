<?php

namespace App\Libraries;

/** Single production check for test-only features (honours CI_ENVIRONMENT set at runtime). */
final class RuntimeEnv
{
    private static ?string $override = null;

    /** Test hook: pretend to run in another environment (null restores). */
    public static function override(?string $env): void
    {
        self::$override = $env;
    }

    public static function name(): string
    {
        return self::$override ?? (defined('ENVIRONMENT') ? ENVIRONMENT : 'production');
    }

    public static function isProduction(): bool
    {
        $env = strtolower(trim((string) (getenv('CI_ENVIRONMENT') ?: (defined('ENVIRONMENT') ? ENVIRONMENT : ''))));
        return $env === 'production' || (defined('ENVIRONMENT') && ENVIRONMENT === 'production');
    }
}
