<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Spec text format normalizer for NEW admin saves (SpecValidator::clean). Only unambiguous fixes:
 *  - capacity unit spacing/casing: "8gb" => "8 GB", "1tb" => "1 TB", "512 Gb" => "512 GB" (GB, TB, MB; the unit must end the word)
 *  - generation spacing/casing: "12th gen" => "12th Gen", "12thgen" => "12th Gen", "8TH GEN" => "8th Gen"
 *  - repeated spaces collapse to one
 * Never guessed: "256SSD" (GB or TB?), "8th Gem" (typo or not?), "Core i5400" (garbled model). Those stay as typed and are listed
 * for manual correction in docs/DATA-CLEANUP-REPORT.md. Idempotent: normalize(normalize(x)) === normalize(x).
 */
final class SpecTextFormat
{
    public static function normalize(string $v): string
    {
        $v = (string) preg_replace('/(?<![\p{L}\p{N}.])(\d+(?:\.\d+)?)\s*(gb|tb|mb)(?![\p{L}\p{N}])/iu', '$1 ' . "\u{0001}" . '$2', $v);
        $v = (string) preg_replace_callback('/\x{0001}(gb|tb|mb)/iu', static fn (array $m): string => strtoupper($m[1]), $v);

        $v = (string) preg_replace_callback(
            '/(?<![\p{L}\p{N}])(\d{1,2})\s*(st|nd|rd|th)\s*gen(?![\p{L}\p{N}])/iu',
            static fn (array $m): string => $m[1] . strtolower($m[2]) . ' Gen',
            $v
        );

        return trim((string) preg_replace('/[ \t]{2,}/u', ' ', $v));
    }
}
