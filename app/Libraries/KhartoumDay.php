<?php

declare(strict_types=1);

namespace App\Libraries;

/** Africa/Khartoum has been UTC+2 all year since 2017 (no DST): a Khartoum calendar day maps to a fixed UTC window. */
final class KhartoumDay
{
    private const OFFSET_SECONDS = 7200;

    /** Start of the Khartoum day `Y-m-d` as a UTC "Y-m-d H:i:s" string, or null when the date is not valid. */
    public static function startUtc(string $ymd): ?string
    {
        $ts = self::parse($ymd);

        return $ts === null ? null : gmdate('Y-m-d H:i:s', $ts - self::OFFSET_SECONDS);
    }

    /** Start of the day AFTER `Y-m-d` in UTC (exclusive upper bound that includes the whole Khartoum day). */
    public static function endExclusiveUtc(string $ymd): ?string
    {
        $ts = self::parse($ymd);

        return $ts === null ? null : gmdate('Y-m-d H:i:s', $ts + 86400 - self::OFFSET_SECONDS);
    }

    private static function parse(string $ymd): ?int
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $ymd, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
