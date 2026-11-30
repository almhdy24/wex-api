<?php

declare(strict_types=1);

namespace App\Validation\Store;

/**
 * Hosting and media limits written through PATCH /admin/settings (docs/HOSTING-LIMITS.md):
 * disk_budget_mb (100..5000, default 800), cron_time_budget_seconds (5..120, default 20),
 * media_max_upload_files (1..20, default 10), media_max_assets (50..800, default 500).
 */
final class HostingSettingsRequest
{
    public const RANGES = [
        'disk_budget_mb'           => [100, 5000],
        'cron_time_budget_seconds' => [5, 120],
        'media_max_upload_files'   => [1, 20],
        'media_max_assets'         => [50, 800],
    ];
    public const DEFAULTS = ['disk_budget_mb' => 800, 'cron_time_budget_seconds' => 20, 'media_max_upload_files' => 10, 'media_max_assets' => 500];
    public const KEYS = ['disk_budget_mb', 'cron_time_budget_seconds', 'media_max_upload_files', 'media_max_assets'];

    /**
     * @param array<string,mixed> $data
     * @return array{0:array<string,string>,1:array<string,string>}
     */
    public static function check(array $data): array
    {
        $clean = [];
        $err   = [];
        foreach (self::RANGES as $k => [$min, $max]) {
            if (!array_key_exists($k, $data)) {
                continue;
            }
            $n = filter_var($data[$k], FILTER_VALIDATE_INT);
            if ($n === false || $n < $min || $n > $max) {
                $err[$k] = lang('Hosting.setting_range', [$min, $max]);
            } else {
                $clean[$k] = (string) $n;
            }
        }

        return [$clean, $err];
    }
}
