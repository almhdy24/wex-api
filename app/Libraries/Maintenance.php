<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Maintenance mode, checked without the database: the `.maintenance` file in the web root (Apache layout) or the
 * flag file mirrored from the admin setting `maintenance_enabled` (SettingService keeps it in sync).
 */
final class Maintenance
{
    public const RETRY_AFTER = 60;

    public static function flagPath(): string
    {
        return WRITEPATH . 'maintenance.flag';
    }

    public static function active(): bool
    {
        if (is_file(self::flagPath()) || is_file(FCPATH . '.maintenance')) {
            return true;
        }

        // spark/CLI inside the packaged core folder: the web root is the parent
        return is_file(ROOTPATH . '../api/index.php') && is_file(ROOTPATH . '../.maintenance');
    }

    public static function syncFlag(bool $on): void
    {
        if ($on) {
            @touch(self::flagPath());
        } else {
            @unlink(self::flagPath());
        }
    }

    /** Paths that keep working so the owner can switch maintenance off and the app can read its config. */
    public static function isExempt(string $path): bool
    {
        $p = '/' . trim($path, '/');

        return (bool) preg_match('#^/(?:index\.php/)?(?:api/v1/(?:admin|auth|app-config|internal)(?:/|$)|api/install(?:/|$))#', $p);
    }
}
